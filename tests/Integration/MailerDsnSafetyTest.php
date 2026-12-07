<?php

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A malformed MAILER_DSN already took production down once: the environment
 * variable held "MAILER_DSN=smtp://..." (key duplicated inside the value), so
 * parse_url() found no scheme, and every page that injected MailerInterface
 * returned 500 -- including pages that never send email. The deploy was fine and
 * the code was fine; a typo in a variable was enough.
 *
 * The contract this pins: injecting the mailer must not build the transport.
 * Building it parses the DSN, so it may only happen when someone actually sends.
 */
class MailerDsnSafetyTest extends WebTestCase
{
    /**
     * Reproduces the production failure exactly: the key duplicated inside the
     * value, which leaves the DSN without a scheme.
     */
    private const BROKEN_DSN = 'MAILER_DSN=smtp://192.168.1.81:1025';

    private ?string $previousEnv = null;

    private ?string $previousServer = null;

    private ?string $previousPutenv = null;

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();

        $this->previousEnv = $_ENV['MAILER_DSN'] ?? null;
        $this->previousServer = $_SERVER['MAILER_DSN'] ?? null;
        $this->previousPutenv = false === getenv('MAILER_DSN') ? null : (string) getenv('MAILER_DSN');

        $_ENV['MAILER_DSN'] = self::BROKEN_DSN;
        $_SERVER['MAILER_DSN'] = self::BROKEN_DSN;
        putenv('MAILER_DSN='.self::BROKEN_DSN);
    }

    protected function tearDown(): void
    {
        $this->restore('MAILER_DSN', $this->previousEnv, $this->previousServer, $this->previousPutenv);

        parent::tearDown();
    }

    public function testMagicLoginStaysUpWithABrokenMailerDsn(): void
    {
        $client = static::createClient();

        $client->request('GET', '/magic-login');

        $this->assertResponseIsSuccessful(
            'A malformed MAILER_DSN must not break the page: parsing the DSN belongs to the moment a message is sent, not to injection.'
        );
    }

    public function testAdminBootsWithABrokenMailerDsn(): void
    {
        $client = static::createClient();

        $client->request('GET', '/login');

        $this->assertResponseIsSuccessful(
            'The password login page injects services that also wrap the mailer; it must not depend on a valid DSN either.'
        );
    }

    private function restore(string $name, ?string $env, ?string $server, ?string $putenv): void
    {
        if (null === $env) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }

        if (null === $server) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }

        if (null === $putenv) {
            putenv($name);
        } else {
            putenv($name.'='.$putenv);
        }
    }
}
