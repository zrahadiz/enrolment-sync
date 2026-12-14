<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Csv\CsvHeader;
use App\Csv\CsvReader;
use App\Csv\CsvRow;
use App\Database\EnrolmentSnapshotReader;
use App\Diff\DatabaseDiffService;
use App\Staging\ImportJobRepository;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;
use PDOException;

final class DatabaseDiffServiceTest extends DatabaseTestCase
{
    public function testPersistentDiffHandlesStaleEqualAndSharedNames(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $suffix = bin2hex(random_bytes(8));
        $email = 'person-' . $suffix . '@example.com';
        $personStatement = $this->connection->prepare(
            "INSERT INTO people (email, first_name, last_name, source_updated_at)
             VALUES (?, 'Stored', 'Person', '2026-01-01T00:00:00Z') RETURNING id"
        );
        $personStatement->execute([$email]);
        $personId = (int) $personStatement->fetchColumn();
        $courses = [];
        foreach (['a', 'b', 'c', 'd'] as $letter) {
            $course = $letter . $suffix;
            $courses[] = $course;
            $statement = $this->connection->prepare('INSERT INTO courses (course_code) VALUES (?) RETURNING id');
            $statement->execute([$course]);
            $courseId = (int) $statement->fetchColumn();
            $timestamp = match ($letter) {
                'c' => '2026-01-02T00:00:00Z',
                'd' => '2026-01-04T00:00:00Z',
                default => '2026-01-01T00:00:00Z',
            };
            $statement = $this->connection->prepare(
                "INSERT INTO enrolments (person_id, course_id, role, status, starts_at, ends_at, source_updated_at)
                 VALUES (?, ?, 'student', 'active', '2026-02-01T00:00:00Z', '2026-11-01T00:00:00Z', ?)"
            );
            $statement->execute([$personId, $courseId, $timestamp]);
        }

        $job = (new ImportJobRepository($this->connection))->create('diff.csv', str_repeat('d', 64));
        $store = RowStagingStore::persistent($this->connection, $job);
        try {
            $validator = new RowValidator();
            $rows = [
                $this->row(1, $email, $courses[0], 'SkipEqual', 'teacher', '2026-01-01T13:00:00'),
                $this->row(2, $email, $courses[1], 'Winner', 'student', '2026-01-02T13:00:00'),
                $this->row(3, $email, $courses[2], 'TieLoser', 'student', '2026-01-02T13:00:00'),
                $this->row(4, $email, $courses[3], 'SkipOlder', 'student', '2026-01-03T13:00:00'),
            ];
            foreach ($rows as $row) {
                $store->append($row, $validator->validate($row));
            }
            $store->classifyFileRows();
            (new DatabaseDiffService())->classify($store, new EnrolmentSnapshotReader($this->connection));
            $actual = iterator_to_array($store->rows(), false);

            self::assertSame(['skip', 'update', 'update', 'skip'], array_column($actual, 'action'));
            self::assertSame(['stale_source', 'ok', 'ok', 'stale_source'], array_column($actual, 'reason'));
            $equal = json_decode($actual[0]['change_details'], true, 512, JSON_THROW_ON_ERROR);
            self::assertStringContainsString('equal', $equal['explanation']);
            self::assertArrayNotHasKey('person', $equal);
            $person = json_decode($actual[1]['change_details'], true, 512, JSON_THROW_ON_ERROR)['person'];
            self::assertSame('Winner', $person['after']['first_name']);
            self::assertSame(2, $person['owner_line']);
            $shared = json_decode($actual[2]['change_details'], true, 512, JSON_THROW_ON_ERROR)['person'];
            self::assertSame($person, $shared);
            $older = json_decode($actual[3]['change_details'], true, 512, JSON_THROW_ON_ERROR);
            self::assertStringContainsString('older', $older['explanation']);
            self::assertArrayNotHasKey('person', $older);
            $statement = $this->connection->prepare('SELECT first_name FROM people WHERE id = ?');
            $statement->execute([$personId]);
            self::assertSame('Stored', $statement->fetchColumn());
            $statement = $this->connection->prepare('SELECT status, base_revision FROM import_jobs WHERE id = ?');
            $statement->execute([$job]);
            $jobRow = $statement->fetch();
            self::assertSame('previewed', $jobRow['status']);
            self::assertSame($store->baseRevision(), (int) $jobRow['base_revision']);
        } finally {
            $store->close();
        }
    }

    public function testSampleAgainstIsolatedEmptySchema(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $schema = 'preview_test_' . bin2hex(random_bytes(8));
        $this->connection->exec('CREATE SCHEMA ' . $schema);
        $this->connection->exec('SET LOCAL search_path TO ' . $schema);
        $sql = file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql');
        self::assertNotFalse($sql);
        $this->connection->exec($sql);

        $job = (new ImportJobRepository($this->connection))->create('sample.csv', str_repeat('a', 64));
        $store = RowStagingStore::persistent($this->connection, $job);
        try {
            $validator = new RowValidator();
            foreach ((new CsvReader())->read(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv') as $row) {
                $store->append($row, $validator->validate($row));
            }
            $store->classifyFileRows();
            (new DatabaseDiffService())->classify($store, new EnrolmentSnapshotReader($this->connection));
            $output = [];
            foreach ($store->rows() as $row) {
                $output[] = [
                    'line' => (int) $row['line_number'],
                    'action' => $row['action'],
                    'reason' => $row['reason'],
                ];
            }

            self::assertCount(36, $output);
            self::assertCount(32, array_filter($output, static fn ($row) => $row['action'] === 'create'));
            self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $output[4]);
            self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $output[9]);
            self::assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $output[14]);
            self::assertSame(['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $output[15]);
            self::assertStringStartsWith('{"rows":[{"line":1,"action":"create","reason":"ok"}', json_encode(
                ['rows' => $output],
                JSON_THROW_ON_ERROR,
            ));
        } finally {
            $store->close();
        }
    }

    public function testDryRunRejectsWritableSnapshot(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $store = RowStagingStore::temporary();
        try {
            $store->classifyFileRows();
            $this->expectException(\InvalidArgumentException::class);
            (new DatabaseDiffService())->classify($store, new EnrolmentSnapshotReader($this->connection));
        } finally {
            $store->close();
        }
    }

    public function testDryRunUsesReadOnlyPostgresAndChoosesEarliestTiedName(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $email = 'new-' . bin2hex(random_bytes(8)) . '@example.com';
        $store = RowStagingStore::temporary();
        try {
            $validator = new RowValidator();
            $rows = [
                $this->row(1, $email, 'A', 'First', 'student', '2026-01-02T13:00:00'),
                $this->row(2, $email, 'B', 'Second', 'student', '2026-01-02T13:00:00'),
            ];
            foreach ($rows as $row) {
                $store->append($row, $validator->validate($row));
            }
            $store->classifyFileRows();
            (new DatabaseDiffService())->classify($store, new EnrolmentSnapshotReader($this->connection));
            $actual = iterator_to_array($store->rows(), false);
            self::assertSame(['create', 'create'], array_column($actual, 'action'));
            foreach ($actual as $row) {
                $person = json_decode($row['change_details'], true, 512, JSON_THROW_ON_ERROR)['person'];
                self::assertNull($person['before']);
                self::assertSame('First', $person['after']['first_name']);
                self::assertSame(1, $person['owner_line']);
            }
        } finally {
            $store->close();
        }
    }

    public function testFailureRollsBackAllStagedDiffBatches(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $job = (new ImportJobRepository($this->connection))->create('failure.csv', str_repeat('f', 64));
        $store = RowStagingStore::persistent($this->connection, $job);
        try {
            $validator = new RowValidator();
            $suffix = bin2hex(random_bytes(8));
            for ($line = 1; $line <= 201; $line++) {
                $row = $this->row(
                    $line,
                    $line . $suffix . '@example.com',
                    'A',
                    'Name',
                    'student',
                    '2026-01-02T13:00:00',
                );
                $store->append($row, $validator->validate($row));
            }
            $store->classifyFileRows();
            $this->connection->exec(
                "CREATE FUNCTION pg_temp.fail_diff_write() RETURNS trigger LANGUAGE plpgsql AS \$\$
                 BEGIN
                    IF NEW.line_number = 201 AND NEW.action IS NOT NULL THEN
                        RAISE EXCEPTION 'injected diff failure';
                    END IF;
                    RETURN NEW;
                 END \$\$"
            );
            $this->connection->exec(
                'CREATE TRIGGER fail_diff_write BEFORE UPDATE ON import_rows
                 FOR EACH ROW EXECUTE FUNCTION pg_temp.fail_diff_write()'
            );
            try {
                (new DatabaseDiffService())->classify($store, new EnrolmentSnapshotReader($this->connection));
                self::fail('The injected failure should stop the diff.');
            } catch (PDOException $exception) {
                self::assertStringContainsString('injected diff failure', $exception->getMessage());
            }
            foreach ($store->rows() as $stored) {
                self::assertNull($stored['action']);
                self::assertNull($stored['reason']);
            }
            self::assertNull($store->baseRevision());
            $statement = $this->connection->prepare('SELECT base_revision FROM import_jobs WHERE id = ?');
            $statement->execute([$job]);
            self::assertNull($statement->fetchColumn());
        } finally {
            $store->close();
        }
    }

    private function row(
        int $line,
        string $email,
        string $course,
        string $name,
        string $role,
        string $updated,
    ): CsvRow {
        $values = [
            'email' => $email,
            'first_name' => $name,
            'last_name' => 'Person',
            'course_code' => $course,
            'role' => $role,
            'starts_at' => '2026-02-01T13:00:00',
            'ends_at' => '2026-11-01T13:00:00',
            'status' => 'active',
            'source_updated_at' => $updated,
        ];
        return new CsvRow(new CsvHeader(array_keys($values)), $line, array_values($values));
    }
}
