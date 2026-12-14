<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Csv\CsvHeader;
use App\Csv\CsvRow;
use App\Staging\ImportJobRepository;
use App\Staging\RawRowCodec;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;

final class RowStagingStoreTest extends DatabaseTestCase
{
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
