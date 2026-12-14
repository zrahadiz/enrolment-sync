<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\DatabaseConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase
{
    public function testGeneratesPostgreSqlDsn(): void
    {
        $config = new DatabaseConfig(
            host: 'localhost',
            port: 5432,
            database: 'sync_test',
            username: 'test_user',
            password: 'test_password',
        );

        self::assertSame(
            'pgsql:host=localhost;port=5432;dbname=sync_test',
            $config->dsn(),
        );
    }

    public function testSupportsCustomDatabasePort(): void
    {
        $config = new DatabaseConfig(
            host: 'db',
            port: 5433,
            database: 'sync_test',
            username: 'test_user',
            password: 'test_password',
        );

        self::assertSame(
            'pgsql:host=db;port=5433;dbname=sync_test',
            $config->dsn(),
        );
    }

    #[DataProvider('invalidPorts')]
    public function testRejectsInvalidPort(int $port): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        new DatabaseConfig(
            host: 'db',
            port: $port,
            database: 'sync_test',
            username: 'test_user',
            password: 'test_password',
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidPorts(): array
    {
        return [
            'negative port' => [-1],
            'zero port' => [0],
            'port exceeds maximum' => [65536],
        ];
    }
}
