<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\SchemaManager;
use PDOException;
use RuntimeException;

final class SchemaManagerTest extends DatabaseTestCase
{
    public function testCreatesRequiredTables(): void
    {
        $statement = $this->connection->query(
            "SELECT table_name
             FROM information_schema.tables
             WHERE table_schema = 'public'
             AND table_type = 'BASE TABLE'
             ORDER BY table_name"
        );

        self::assertNotFalse($statement);

        $tables = $statement->fetchAll(
            \PDO::FETCH_COLUMN
        );

        self::assertSame(
            [
                'courses',
                'enrolments',
                'import_conflict_resolutions',
                'import_jobs',
                'import_rows',
                'import_snapshot_previews',
                'import_snapshot_removals',
                'people',
                'sync_state',
            ],
            $tables,
        );
    }

    public function testInitialisesSyncState(): void
    {
        $statement = $this->connection->query(
            'SELECT id, revision FROM sync_state'
        );

        self::assertNotFalse($statement);

        $rows = $statement->fetchAll();

        self::assertCount(1, $rows);
        self::assertSame(1, (int) $rows[0]['id']);
        self::assertSame(0, (int) $rows[0]['revision']);
    }

    public function testSchemaCreationIsRepeatable(): void
    {
        $this->connection->rollBack();

        $manager = new SchemaManager(
            $this->connection,
            dirname(__DIR__, 2) . '/database/schema.sql',
        );

        $manager->createSchema();
        $manager->createSchema();

        $statement = $this->connection->query(
            'SELECT COUNT(*) FROM sync_state'
        );

        self::assertNotFalse($statement);

        self::assertSame(
            1,
            (int) $statement->fetchColumn(),
        );
    }

    public function testRejectsActiveTransaction(): void
    {
        $manager = new SchemaManager(
            $this->connection,
            dirname(__DIR__, 2) . '/database/schema.sql',
        );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Schema creation requires a connection without an active transaction.'
        );

        $manager->createSchema();
    }

    public function testRejectsMissingSchemaFile(): void
    {
        $manager = new SchemaManager(
            $this->connection,
            __DIR__ . '/nonexistent-schema.sql',
        );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Database schema file is missing or unreadable.'
        );

        $manager->createSchema();
    }

    public function testRollsBackFailedSchemaCreation(): void
    {
        $this->connection->rollBack();

        $schemaPath = tempnam(
            sys_get_temp_dir(),
            'sync_schema_',
        );

        self::assertNotFalse($schemaPath);

        try {
            $written = file_put_contents(
                $schemaPath,
                'CREATE TABLE schema_rollback_probe (id INTEGER);
                 SELECT * FROM nonexistent_rollback_probe;'
            );

            self::assertNotFalse($written);

            $manager = new SchemaManager(
                $this->connection,
                $schemaPath,
            );

            try {
                $manager->createSchema();

                self::fail(
                    'Invalid schema execution should fail.'
                );
            } catch (PDOException $exception) {
                self::assertSame(
                    '42P01',
                    (string) $exception->getCode(),
                );
            }

            self::assertFalse(
                $this->connection->inTransaction()
            );

            $statement = $this->connection->query(
                "SELECT to_regclass(
                    'public.schema_rollback_probe'
                ) IS NULL"
            );

            self::assertNotFalse($statement);

            self::assertTrue(
                $statement->fetchColumn()
            );
        } finally {
            unlink($schemaPath);
        }
    }
}
