<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Csv\CsvHeader;
use App\Csv\CsvRow;
use App\Staging\ImportJobRepository;
use App\Staging\RawRowCodec;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;
use RuntimeException;
use Tests\Support\FileClassificationScenarios;

final class RowStagingStoreTest extends DatabaseTestCase
{
    use FileClassificationScenarios;

    public function testClassifiesFileRowsInPostgres(): void
    {
        $jobId = (new ImportJobRepository($this->connection))->create('example.csv', str_repeat('b', 64));
        $store = RowStagingStore::persistent($this->connection, $jobId);
        try {
            $this->assertFileClassification($store);
        } finally {
            $store->close();
        }
    }

    public function testClassificationIsIsolatedByJob(): void
    {
        $jobs = new ImportJobRepository($this->connection);
        $first = RowStagingStore::persistent($this->connection, $jobs->create('a.csv', str_repeat('c', 64)));
        $second = RowStagingStore::persistent($this->connection, $jobs->create('b.csv', str_repeat('d', 64)));
        try {
            $validator = new RowValidator();
            $student = $this->classificationRow(1, 'same@example.com', 'student', '2026-06-01T12:00:00');
            $teacher = $this->classificationRow(1, 'same@example.com', 'teacher', '2026-06-01T12:00:00');
            $first->append($student, $validator->validate($student));
            $second->append($teacher, $validator->validate($teacher));
            $second->flush();
            $first->classifyFileRows();
            $rows = iterator_to_array($first->rows(), false);
            self::assertNull($rows[0]['action']);
            self::assertNull($rows[0]['reason']);
        } finally {
            $first->close();
            $second->close();
        }
    }

    public function testRejectsClassificationAfterDatabaseDiffResults(): void
    {
        $jobId = (new ImportJobRepository($this->connection))->create('diff.csv', str_repeat('e', 64));
        $store = RowStagingStore::persistent($this->connection, $jobId);
        try {
            $row = $this->classificationRow(1, 'same@example.com', 'student', '2026-06-01T12:00:00');
            $store->append($row, (new RowValidator())->validate($row));
            $store->flush();
            $statement = $this->connection->prepare(
                "UPDATE import_rows SET action = 'create', reason = 'ok' WHERE import_job_id = ?"
            );
            $statement->execute([$jobId]);
            $this->expectException(RuntimeException::class);
            $store->classifyFileRows();
        } finally {
            $store->close();
        }
    }

    public function testClassificationRespectsCallerTransaction(): void
    {
        $jobId = (new ImportJobRepository($this->connection))->create('transaction.csv', str_repeat('f', 64));
        $store = RowStagingStore::persistent($this->connection, $jobId);
        try {
            $validator = new RowValidator();
            foreach ([1, 2] as $line) {
                $row = $this->classificationRow($line, 'same@example.com', 'student', '2026-06-01T12:00:00');
                $store->append($row, $validator->validate($row));
            }
            $store->flush();
            $this->connection->exec('SAVEPOINT before_classification');

            $store->classifyFileRows();
            $rows = iterator_to_array($store->rows(), false);
            self::assertSame('duplicate_in_file', $rows[1]['reason']);

            $this->connection->exec('ROLLBACK TO SAVEPOINT before_classification');
            $statement = $this->connection->prepare(
                'SELECT COUNT(*) FROM import_rows WHERE import_job_id = ? AND action IS NOT NULL'
            );
            $statement->execute([$jobId]);
            self::assertSame(0, (int) $statement->fetchColumn());
            $this->connection->exec('RELEASE SAVEPOINT before_classification');
        } finally {
            $store->close();
        }
    }

    public function testStagesRowsWithoutChangingDomainTables(): void
    {
        $before = [];
        foreach (['people', 'courses', 'enrolments'] as $table) {
            $statement = $this->connection->query('SELECT COUNT(*) FROM ' . $table);
            self::assertNotFalse($statement);
            $before[$table] = (int) $statement->fetchColumn();
        }
        $jobId = (new ImportJobRepository($this->connection))->create('example.csv', str_repeat('a', 64));
        $store = RowStagingStore::persistent($this->connection, $jobId);
        $header = new CsvHeader([
            'email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at',
            'status', 'source_updated_at', 'extra',
        ]);
        $valid = new CsvRow($header, 1, [
            'USER@example.com', 'Jane', 'Doe', 'CS1', 'student', '2026-01-01T12:00:00',
            '2026-12-01T12:00:00', 'active', '2026-01-01T12:00:00', "\xFF\0",
        ]);
        $invalid = new CsvRow($header, 2, [], true);
        $validator = new RowValidator();
        $store->append($valid, $validator->validate($valid));
        $store->append($invalid, $validator->validate($invalid));
        $rows = iterator_to_array($store->rows(), false);

        self::assertCount(2, $rows);
        self::assertSame('user@example.com', $rows[0]['email']);
        self::assertNull($rows[0]['action']);
        self::assertSame('skip', $rows[1]['action']);
        self::assertSame('missing_field', $rows[1]['reason']);
        self::assertSame($valid->values, (new RawRowCodec())->decode(1, $rows[0]['raw_data'])->values);
        foreach (['people', 'courses', 'enrolments'] as $table) {
            $statement = $this->connection->query('SELECT COUNT(*) FROM ' . $table);
            self::assertNotFalse($statement);
            self::assertSame($before[$table], (int) $statement->fetchColumn());
        }
        $store->close();
    }

    public function testTemporaryStagingDoesNotChangePostgresTables(): void
    {
        $tables = ['people', 'courses', 'enrolments', 'import_jobs', 'import_rows', 'sync_state'];
        $before = [];
        foreach ($tables as $table) {
            $statement = $this->connection->query('SELECT COUNT(*) FROM ' . $table);
            self::assertNotFalse($statement);
            $before[$table] = (int) $statement->fetchColumn();
        }

        $store = RowStagingStore::temporary();
        try {
            $row = new CsvRow(new CsvHeader(['email']), 1, ['invalid']);
            $store->append($row, (new RowValidator())->validate($row));
            $store->flush();
        } finally {
            $store->close();
        }

        foreach ($tables as $table) {
            $statement = $this->connection->query('SELECT COUNT(*) FROM ' . $table);
            self::assertNotFalse($statement);
            self::assertSame($before[$table], (int) $statement->fetchColumn());
        }
    }
}
