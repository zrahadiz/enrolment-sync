<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;

final class ConnectionFactoryTest extends DatabaseTestCase
{
    public function testConnectsToTestDatabase(): void
    {
        $statement = $this->connection->query(
            'SELECT current_database()'
        );

        self::assertNotFalse($statement);

        self::assertSame(
            'sync_test',
            $statement->fetchColumn(),
        );
    }

    public function testUsesDedicatedTestUser(): void
    {
        $statement = $this->connection->query(
            'SELECT current_user'
        );

        self::assertNotFalse($statement);

        self::assertSame(
            'sync_test',
            $statement->fetchColumn(),
        );
    }

    public function testDatabaseSessionUsesUtc(): void
    {
        $statement = $this->connection->query(
            'SHOW TIME ZONE'
        );

        self::assertNotFalse($statement);

        self::assertSame(
            'UTC',
            $statement->fetchColumn(),
        );
    }

    public function testUsesExceptionErrorMode(): void
    {
        self::assertSame(
            PDO::ERRMODE_EXCEPTION,
            $this->connection->getAttribute(
                PDO::ATTR_ERRMODE
            ),
        );
    }

    public function testUsesAssociativeFetchMode(): void
    {
        self::assertSame(
            PDO::FETCH_ASSOC,
            $this->connection->getAttribute(
                PDO::ATTR_DEFAULT_FETCH_MODE
            ),
        );
    }
}
