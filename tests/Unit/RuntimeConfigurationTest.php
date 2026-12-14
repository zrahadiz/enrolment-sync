<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RuntimeConfigurationTest extends TestCase
{
    public function testPhpVersionIs84(): void
    {
        self::assertSame(8, PHP_MAJOR_VERSION);
        self::assertSame(4, PHP_MINOR_VERSION);
    }

    public function testRequiredExtensionsAreAvailable(): void
    {
        $extensions = [
            'pdo',
            'pdo_pgsql',
            'mbstring',
            'intl',
        ];

        foreach ($extensions as $extension) {
            self::assertTrue(
                extension_loaded($extension),
                sprintf('Required extension is missing: %s', $extension)
            );
        }
    }

    public function testTimezoneIsUtc(): void
    {
        self::assertSame('UTC', date_default_timezone_get());
    }
}
