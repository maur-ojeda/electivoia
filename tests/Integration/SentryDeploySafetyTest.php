<?php

namespace App\Tests\Integration;

use Sentry\Options;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The two properties that make this integration safe to deploy rather than just
 * functional: it must stay inert when nobody supplied a DSN, and the noise
 * policy must be exactly what the log pipeline already declares.
 *
 * SentryWiringTest proves the bundle is wired and the values are present; this
 * one proves the "nothing extra" half. A stray third exclusion (a blanket
 * \Throwable, a 403 added "just in case") would silently hide real errors and
 * no other test would notice.
 */
class SentryDeploySafetyTest extends KernelTestCase
{
    public function testNoDsnMeansTheSdkIsInert(): void
    {
        self::bootKernel();

        $env = $_SERVER['SENTRY_DSN'] ?? $_ENV['SENTRY_DSN'] ?? getenv('SENTRY_DSN');
        if (false !== $env && null !== $env && '' !== $env) {
            $this->markTestSkipped('SENTRY_DSN is set in this environment; cannot assert the unset path.');
        }

        $this->assertNull(
            $this->getOptions()->getDsn(),
            'With no SENTRY_DSN the options must carry no DSN, so HttpTransport skips every event instead of failing.'
        );
    }

    public function testTheNoisePolicyMatchesMonologExactly(): void
    {
        self::bootKernel();

        $this->assertSame(
            [NotFoundHttpException::class, MethodNotAllowedHttpException::class],
            $this->getOptions()->getIgnoreExceptions(),
            'ignore_exceptions must be exactly monolog.yaml excluded_http_codes [404, 405] and nothing else.'
        );
    }

    private function getOptions(): Options
    {
        $options = static::getContainer()->get('sentry.client.options');
        $this->assertInstanceOf(Options::class, $options);

        return $options;
    }
}
