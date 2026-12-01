<?php

namespace App\Tests\Integration;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\MailboxListHeader;

/**
 * Passwordless login is the only way most users get in, and it fails in the one
 * way nobody notices: the controller catches every exception to avoid revealing
 * whether a RUT exists, so a broken message renders the same "sent" page as a
 * working one.
 *
 * The message carried no From header at all, and Symfony's Mailer throws
 * `An email must have a "From" or a "Sender" header` while preparing the
 * payload -- before any network call -- so no link ever left the server.
 *
 * Assertions read the profiler's mailer collector, not the message logger
 * listener: the listener implements ResetInterface, and KernelBrowser resets
 * services after every request, so it is always empty by the time a functional
 * test looks at it.
 */
class MagicLinkTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-magic@test.local';
    private const NAME_PREFIX = 'ZZ Magic ';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');

        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.email LIKE :pattern')
            ->setParameter('pattern', '%'.self::EMAIL_SUFFIX)
            ->execute();
    }

    protected function tearDown(): void
    {
        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.email LIKE :pattern')
            ->setParameter('pattern', '%'.self::EMAIL_SUFFIX)
            ->execute();
        $this->em->clear();
        parent::tearDown();
    }

    public function testRequestingALinkSendsAnEmailFromTheVerifiedDomain(): void
    {
        $user = $this->createUser('alumno.magic');

        $client = static::getClient();
        $client->enableProfiler();
        $client->request('POST', '/magic-login', ['rut' => $user->getRut()]);

        $this->assertResponseIsSuccessful();

        $sent = $this->sentEmails($client);
        $this->assertCount(1, $sent, 'A magic link request must produce exactly one email.');

        /** @var Email $email */
        $email = $sent[0];
        $this->assertSame(
            $user->getEmail(),
            $email->getTo()[0]->getAddress(),
            'The link must go to the address on file.'
        );

        // The envelope sender is what the listener attaches; From is derived
        // from it while the payload is prepared, so the prepared headers are
        // the only place that shows what Resend actually receives.
        $fromHeader = $email->getPreparedHeaders()->get('From');
        if (!$fromHeader instanceof MailboxListHeader) {
            $this->fail('A message without a From header is rejected before it is ever delivered.');
        }

        $this->assertSame(
            'noreply@electivoia.mojeda.site',
            $fromHeader->getAddresses()[0]->getAddress(),
            'Without a From on the domain verified in Resend the message is never built, let alone delivered.'
        );
    }

    public function testAFormattedRutFindsTheUser(): void
    {
        $user = $this->createUser('alumno.formateado');
        $formatted = $this->formattedRut('alumno.formateado');

        $client = static::getClient();
        $client->enableProfiler();
        $client->request('POST', '/magic-login', ['rut' => $formatted]);

        $this->assertResponseIsSuccessful();

        $sent = $this->sentEmails($client);
        $this->assertCount(
            1,
            $sent,
            'The form asks for the RUT the way people write it (12.345.678-9), so the lookup must normalize it exactly as storage does.'
        );
        $this->assertSame($user->getEmail(), $sent[0]->getTo()[0]->getAddress());
    }

    /**
     * The listener records each message twice: once when the bus queues it and
     * once when the transport actually sends it. Only the second one proves
     * delivery was attempted, so the queued copy is filtered out.
     *
     * @return Email[]
     */
    private function sentEmails(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client): array
    {
        $profile = $client->getProfile();
        $this->assertNotFalse($profile, 'The profiler must be enabled to assert on mail.');

        $events = $profile->getCollector('mailer')->getEvents();

        $sent = [];
        foreach ($events->getEvents() as $event) {
            if (!$event->isQueued()) {
                $message = $event->getMessage();
                $this->assertInstanceOf(Email::class, $message);
                $sent[] = $message;
            }
        }

        return $sent;
    }

    /**
     * A RUT the way the login form asks for it: grouped and with the check
     * digit, which is exactly what AppUserProvider::normalizeRut() has to strip.
     */
    private function formattedRut(string $prefix): string
    {
        $n = abs(crc32($prefix)) % 900 + 100;

        return "96.700.{$n}-".($n % 9 + 1);
    }

    private function createUser(string $prefix): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles(['ROLE_STUDENT']);
        $user->setActive(true);
        $user->setFullName(self::NAME_PREFIX.substr(md5($prefix), 0, 8));
        $user->setRut($this->formattedRut($prefix));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
