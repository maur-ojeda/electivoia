<?php

namespace App\Tests\Integration;

use Sentry\Options;
use Sentry\SentryBundle\EventListener\ErrorListener;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The error reporting wiring is invisible until something breaks in production,
 * and then it is the only thing that tells you what broke. A silent regression
 * (the yaml removed, the listener disabled, PII switched on for a school app)
 * would only be noticed the day you need it and find nothing.
 *
 * These assertions pin the decisions, not the vendor defaults: the bundle ships
 * register_error_listener: true, traces 0 and PII off, so a config that never
 * existed would keep most of this green. What is pinned here is that the bundle
 * is wired at all and that the noise/PII policy matches what the project already
 * declared for its logs.
 */
class SentryWiringTest extends KernelTestCase
{
    public function testTheErrorListenerIsRegistered(): void
    {
        self::bootKernel();

        $this->assertTrue(
            static::getContainer()->has(ErrorListener::class),
            'Without the error listener, exceptions never reach GlitchTip.'
        );
    }

    public function testTheSampleRateIsLowEnoughForATinyProductionServer(): void
    {
        $options = $this->getOptions();

        $this->assertSame(
            0.01,
            $options->getTracesSampleRate(),
            'Tracing at a higher rate on this traffic profile is noise, not signal.'
        );
    }

    public function testTheSameNoisePolicyAsTheLogPipelineIsApplied(): void
    {
        $options = $this->getOptions();

        $ignored = $options->getIgnoreExceptions();

        $this->assertContains(
            NotFoundHttpException::class,
            $ignored,
            'A 404 is already declared noise in monolog.yaml (excluded_http_codes: [404, 405]).'
        );
        $this->assertContains(
            MethodNotAllowedHttpException::class,
            $ignored,
            'A 405 is already declared noise in monolog.yaml (excluded_http_codes: [404, 405]).'
        );
    }

    public function testPersonalDataIsNeverSent(): void
    {
        $options = $this->getOptions();

        $this->assertFalse(
            $options->shouldSendDefaultPii(),
            'This application handles minors\' data: no IP, no cookies, no request body.'
        );
    }

    private function getOptions(): Options
    {
        self::bootKernel();

        $options = static::getContainer()->get('sentry.client.options');
        $this->assertInstanceOf(Options::class, $options);

        return $options;
    }
}
