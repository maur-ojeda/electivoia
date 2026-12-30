<?php

namespace App\Tests\Integration;

use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * S01: Primer ingreso obliga al cambio de contraseña.
 *
 * - Usuario con mustChangePassword=true es redirigido a /change-password
 *   en cualquier ruta protegida.
 * - Puede cerrar sesión desde la página de cambio.
 * - Formulario valida: mínimo 8 chars, no puede contener RUT, debe confirmar.
 * - Tras cambio exitoso, mustChangePassword=false y puede acceder normalmente.
 */
class ForcePasswordChangeTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-force-pwd@test.local';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var User[] */
    private array $usersToDelete = [];

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->usersToDelete = [];
        $this->purgeTestUsers();
    }

    protected function tearDown(): void
    {
        $this->purgeTestUsers();
        parent::tearDown();
    }

    public function testUserWithMustChangePasswordIsRedirectedOnAnyRoute(): void
    {
        $user = $this->createUser('s01-redirect', mustChange: true);

        $this->client->loginUser($user, 'main');
        $this->client->request('GET', '/student/courses');

        $this->assertResponseRedirects('/change-password', null, 'S01: usuario con mustChangePassword debe ser redirigido.');
    }

    public function testUserWithoutMustChangePasswordIsNotRedirected(): void
    {
        $user = $this->createUser('s01-no-redirect', mustChange: false, role: 'ROLE_ADMIN');

        $this->client->loginUser($user, 'main');
        $this->client->request('GET', '/admin');

        // No redirect to /change-password (may redirect elsewhere but not there)
        $location = $this->client->getResponse()->headers->get('Location') ?? '';
        $this->assertStringNotContainsString('change-password', $location, 'S01: usuario sin mustChangePassword NO debe ser redirigido a change-password.');
    }

    public function testChangePasswordRejectsTooShort(): void
    {
        $user = $this->createUser('s01-too-short', mustChange: true);

        $this->client->loginUser($user, 'main');
        $this->client->request('POST', '/change-password', [
            'new_password' => 'short',
            'confirm_password' => 'short',
        ]);

        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('8 caracteres', $body, 'S01: contraseña corta debe mostrar error de longitud.');
    }

    public function testChangePasswordRejectsRutInPassword(): void
    {
        $user = $this->createUser('s01-rut-pwd', mustChange: true);
        // RUT is 11.000.XXX-Y → digits are 11000XXX
        $rutDigits = preg_replace('/[^0-9Kk]/', '', $user->getRut() ?? '');
        $badPassword = 'pass_'.$rutDigits.'_end';

        $this->client->loginUser($user, 'main');
        $this->client->request('POST', '/change-password', [
            'new_password' => $badPassword,
            'confirm_password' => $badPassword,
        ]);

        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('RUT', $body, 'S01: contraseña con RUT debe mostrar error.');
    }

    #[DataProvider('rutBodyPasswords')]
    public function testChangePasswordRejectsRutWithoutCheckDigit(string $format): void
    {
        $user = $this->createUser('s01-rut-body', mustChange: true);
        $body = explode('-', (string) $user->getRut())[0];
        $badPassword = match ($format) {
            'plain' => $body,
            'dotted' => number_format((int) $body, 0, ',', '.'),
            'wrapped' => 'clave'.$body,
        };

        $this->client->loginUser($user, 'main');
        $this->client->request('POST', '/change-password', [
            'new_password' => $badPassword,
            'confirm_password' => $badPassword,
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('no puede contener tu RUT', (string) $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function rutBodyPasswords(): iterable
    {
        yield 'the CSV initial password' => ['plain'];
        yield 'with thousands dots' => ['dotted'];
        yield 'inside other text' => ['wrapped'];
    }

    public function testChangePasswordRejectsMismatch(): void
    {
        $user = $this->createUser('s01-mismatch', mustChange: true);

        $this->client->loginUser($user, 'main');
        $this->client->request('POST', '/change-password', [
            'new_password' => 'ValidPass1!',
            'confirm_password' => 'DifferentPass1!',
        ]);

        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('no coinciden', $body, 'S01: contraseñas distintas deben mostrar error de confirmación.');
    }

    public function testChangePasswordSuccessClearsFlagAndRedirects(): void
    {
        $user = $this->createUser('s01-success', mustChange: true);
        $userId = $user->getId();

        $this->client->loginUser($user, 'main');
        $this->client->request('POST', '/change-password', [
            'new_password' => 'NuevoPass123!',
            'confirm_password' => 'NuevoPass123!',
        ]);

        $this->assertResponseRedirects('/login', null, 'S01: cambio exitoso debe redirigir al login.');

        $this->em->clear();
        $refreshed = $this->em->find(User::class, $userId);
        $this->assertNotNull($refreshed);
        $this->assertFalse($refreshed->isMustChangePassword(), 'S01: mustChangePassword debe ser false tras cambio exitoso.');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function purgeTestUsers(): void
    {
        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.email LIKE :pattern')
            ->setParameter('pattern', '%'.self::EMAIL_SUFFIX)
            ->execute();
    }

    private function createUser(string $prefix, bool $mustChange, string $role = 'ROLE_STUDENT'): User
    {
        $school = $this->em->getRepository(School::class)->findOneBy(['slug' => 'liceo-ficticio-electivoia']);

        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles([$role]);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setFullName('Test S01 '.strtoupper($prefix));
        $user->setMustChangePassword($mustChange);
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("11.000.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'InitialPass!'));

        $this->em->persist($user);
        $this->em->flush();
        $this->usersToDelete[] = $user;

        return $user;
    }
}
