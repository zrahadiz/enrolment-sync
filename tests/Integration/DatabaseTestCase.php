<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class DatabaseTestCase extends TestCase
{
    final protected PDO $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $config = $this->createTestDatabaseConfig();

        $this->connection = (new ConnectionFactory($config))
            ->create();

        $this->assertTestDatabase();

        $schemaManager = new SchemaManager(
            $this->connection,
            dirname(__DIR__, 2) . '/database/schema.sql',
        );

        $schemaManager->createSchema();

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (
            isset($this->connection)
            && $this->connection->inTransaction()
        ) {
            $this->connection->rollBack();
        }

        unset($this->connection);

        parent::tearDown();
    }

    private function createTestDatabaseConfig(): DatabaseConfig
    {
        $database = $this->readEnvironment('TEST_DB_NAME');
        $username = $this->readEnvironment('TEST_DB_USER');

        if ($database !== 'sync_test') {
            throw new RuntimeException(
                'Integration tests require the sync_test database.'
            );
        }

        if ($username !== 'sync_test') {
            throw new RuntimeException(
                'Integration tests require the sync_test user.'
            );
        }

        $port = filter_var(
            $this->readEnvironment('TEST_DB_PORT'),
            FILTER_VALIDATE_INT,
        );

        if ($port === false) {
            throw new RuntimeException(
                'TEST_DB_PORT must be a valid integer.'
            );
        }

        return new DatabaseConfig(
            host: $this->readEnvironment('TEST_DB_HOST'),
            port: $port,
            database: $database,
            username: $username,
            password: $this->readEnvironment('TEST_DB_PASSWORD'),
        );
    }

    private function assertTestDatabase(): void
    {
        $statement = $this->connection->query(
            'SELECT
                current_database() AS database,
                current_user AS username'
        );

        if ($statement === false) {
            throw new RuntimeException(
                'Could not verify the integration test database.'
            );
        }

        $result = $statement->fetch();

        if (
            !is_array($result)
            || $result['database'] !== 'sync_test'
            || $result['username'] !== 'sync_test'
        ) {
            throw new RuntimeException(
                'Unsafe integration test database connection.'
            );
        }
    }

    private function readEnvironment(string $name): string
    {
        $value = getenv($name);

        if ($value === false || $value === '') {
            throw new RuntimeException(
                sprintf(
                    'Environment variable %s is required.',
                    $name,
                )
            );
        }

        return $value;
    }
}
