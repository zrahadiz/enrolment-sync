<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\EnrolmentSnapshotReader;
use App\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConcurrentSnapshotTest extends TestCase
{
    public function testConcurrentCommitDoesNotChangeExistingSnapshot(): void
    {
        $readerConnection = $this->testConnection();
        $writerConnection = $this->testConnection();
        (new SchemaManager($readerConnection, dirname(__DIR__, 2) . '/database/schema.sql'))->createSchema();
        $email = 'snapshot-' . bin2hex(random_bytes(12)) . '@example.com';
        $created = false;
        try {
            $readerConnection->beginTransaction();
            $readerConnection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $reader = new EnrolmentSnapshotReader($readerConnection);
            $identity = [['email' => $email, 'course_code' => 'not-present']];
            self::assertNull($reader->find($identity)[0]['person_id']);

            $writerConnection->beginTransaction();
            $statement = $writerConnection->prepare(
                "INSERT INTO people (email, first_name, last_name, source_updated_at)
                 VALUES (?, 'Snapshot', 'Test', '2026-01-01T00:00:00Z')"
            );
            $statement->execute([$email]);
            $writerConnection->commit();
            $created = true;
            self::assertNull($reader->find($identity)[0]['person_id']);

            $readerConnection->rollBack();
            $readerConnection->beginTransaction();
            $readerConnection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $newReader = new EnrolmentSnapshotReader($readerConnection);
            self::assertNotNull($newReader->find($identity)[0]['person_id']);
        } finally {
            if ($readerConnection->inTransaction()) {
                $readerConnection->rollBack();
            }
            if ($writerConnection->inTransaction()) {
                $writerConnection->rollBack();
            }
            if ($created) {
                $statement = $writerConnection->prepare('DELETE FROM people WHERE email = ?');
                $statement->execute([$email]);
            }
        }
    }

    private function testConnection(): PDO
    {
        $values = [];
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $key) {
            $value = getenv('TEST_DB_' . $key);
            if ($value === false || $value === '') {
                throw new RuntimeException('Test database configuration is incomplete.');
            }
            $values[$key] = $value;
        }
        if ($values['NAME'] !== 'sync_test' || $values['USER'] !== 'sync_test') {
            throw new RuntimeException('Unsafe test database configuration.');
        }
        $connection = (new ConnectionFactory(new DatabaseConfig(
            $values['HOST'],
            (int) $values['PORT'],
            $values['NAME'],
            $values['USER'],
            $values['PASSWORD'],
        )))->create();
        $identity = $connection->query('SELECT current_database() AS database, current_user AS username');
        $row = $identity === false ? false : $identity->fetch();
        if (!is_array($row) || $row['database'] !== 'sync_test' || $row['username'] !== 'sync_test') {
            throw new RuntimeException('Unsafe test database connection.');
        }
        return $connection;
    }
}
