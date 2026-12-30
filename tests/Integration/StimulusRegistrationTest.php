<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Controllers are registered by hand in assets/bootstrap.js. One that a template
 * uses but nobody registered fails silently: the button just does nothing.
 */
final class StimulusRegistrationTest extends TestCase
{
    public function testEveryControllerUsedByATemplateIsRegistered(): void
    {
        $root = \dirname(__DIR__, 2);
        preg_match_all("/app\.register\('([^']+)'/", (string) file_get_contents($root.'/assets/bootstrap.js'), $registered);

        $used = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            preg_match_all('/data-controller="([^"{]+)"/', (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $names) {
                $used = [...$used, ...preg_split('/\s+/', trim($names))];
            }
        }

        self::assertNotEmpty($used);
        self::assertSame([], array_values(array_diff(array_unique($used), $registered[1])));
    }
}
