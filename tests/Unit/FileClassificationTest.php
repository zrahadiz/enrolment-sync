<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Staging\RowStagingStore;
use App\Csv\CsvReader;
use App\Validation\RowValidator;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileClassificationScenarios;

final class FileClassificationTest extends TestCase
{
    use FileClassificationScenarios;

    public function testClassifiesFileRowsInTemporaryStore(): void
    {
        $store = RowStagingStore::temporary();
        try {
            $this->assertFileClassification($store);
        } finally {
            $store->close();
        }
    }

    public function testFindsRoleConflictFarApartInFile(): void
    {
        $store = RowStagingStore::temporary();
        $validator = new RowValidator();
        try {
            for ($line = 1; $line <= 5000; $line++) {
                $email = $line === 1 || $line === 5000 ? 'shared@example.com' : 'u' . $line . '@example.com';
                $role = $line === 5000 ? 'teacher' : 'student';
                $row = $this->classificationRow($line, $email, $role, '2026-06-01T12:00:00');
                $store->append($row, $validator->validate($row));
            }
            $store->classifyFileRows();
            $count = 0;
            $conflicts = [];
            foreach ($store->rows() as $row) {
                $count++;
                if ($row['reason'] === 'role_conflict_in_file') {
                    $conflicts[] = (int) $row['line_number'];
                }
            }
            self::assertSame(5000, $count);
            self::assertSame([1, 5000], $conflicts);
        } finally {
            $store->close();
        }
    }

    public function testClassifiesSampleRowsBeforeDatabaseDiff(): void
    {
        $store = RowStagingStore::temporary();
        $validator = new RowValidator();
        try {
            foreach ((new CsvReader())->read(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv') as $row) {
                $store->append($row, $validator->validate($row));
            }
            $store->classifyFileRows();
            $results = [];
            foreach ($store->rows() as $row) {
                $results[(int) $row['line_number']] = [$row['action'], $row['reason']];
            }
            self::assertCount(36, $results);
            self::assertSame(['skip', 'invalid_email'], $results[5]);
            self::assertSame(['skip', 'missing_field'], $results[10]);
            self::assertSame(['conflict', 'role_conflict_in_file'], $results[15]);
            self::assertSame(['conflict', 'role_conflict_in_file'], $results[16]);
            self::assertCount(32, array_filter($results, static fn ($result) => $result === [null, null]));
        } finally {
            $store->close();
        }
    }
}
