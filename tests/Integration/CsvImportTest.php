<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Student CSV import has to accept the files schools actually export.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
final class CsvImportTest extends WebTestCase
{
    private const RUT = '77123457-3';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $path = '';

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    #[DataProvider('files')]
    public function testImportsStudent(string $contents): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['rut' => '30100001-4']);
        self::assertNotNull($admin, 'Run app:usability:seed first.');
        $this->path = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->path, $contents);

        $this->client->loginUser($admin, 'main');
        $this->client->request('POST', '/admin/users/import', [], [
            'csv_file' => new UploadedFile($this->path, 'alumnos.csv', 'text/csv', null, true),
        ]);

        self::assertResponseIsSuccessful();
        $this->em->clear();
        $student = $this->em->getRepository(User::class)->findOneBy(['rut' => self::RUT]);
        self::assertNotNull($student);
        self::assertSame('Begoña Núñez', $student->getFullName());
        self::assertEqualsWithDelta(6.2, $student->getAverageGrade(), 0.001);
    }

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        $comma = "rut,nombre,grado,promedio,email\n".self::RUT.",Begoña Núñez,3M,6.2,\n";
        $excel = "rut;nombre;grado;promedio;email\r\n".self::RUT.";Begoña Núñez;3M;6,2;\r\n";

        yield 'comma separated' => [$comma];
        yield 'excel: semicolon and decimal comma' => [$excel];
        yield 'excel: with BOM' => ["\xEF\xBB\xBF".$excel];
        yield 'excel: Windows-1252' => [mb_convert_encoding($excel, 'Windows-1252', 'UTF-8')];
        yield 'comma header, semicolon row' => ["rut,nombre,grado,promedio,email\n".self::RUT.";Begoña Núñez;3M;6.2;\n"];
    }

    private function cleanUp(): void
    {
        if ('' !== $this->path && is_file($this->path)) {
            unlink($this->path);
        }
        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.rut = :rut')
            ->setParameter('rut', self::RUT)
            ->execute();
    }
}
