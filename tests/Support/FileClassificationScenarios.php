<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Csv\CsvHeader;
use App\Csv\CsvRow;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;
use RuntimeException;

trait FileClassificationScenarios
{
    private function assertFileClassification(RowStagingStore $store): void
    {
        $validator = new RowValidator();
        $records = [
            [1, ' SAME@example.com ', 'student', '2026-06-01T12:00:00', 'Name'],
            [2, 'same@example.com', 'student', '2026-05-01T12:00:00', 'Name'],
            [3, 'same@example.com', 'student', '2026-07-01T12:00:00', 'Name'],
            [4, 'same@example.com', 'student', '2026-06-01T12:00:00', 'Name'],
            [5, 'same@example.com', 'teacher', '2026-07-01T12:00:00', ''],
            [6, 'other@example.com', 'student', '2026-06-01T12:00:00', 'Name'],
            [7, 'other@example.com', 'student', '2026-05-01T12:00:00', 'Name'],
            [8, 'other@example.com', 'teacher', '2026-07-01T12:00:00', 'Name'],
            [9, 'alone@example.com', 'student', '2026-06-01T12:00:00', 'Name'],
        ];
        foreach ($records as [$line, $email, $role, $updated, $first]) {
            $row = $this->classificationRow($line, $email, $role, $updated, $first);
            $store->append($row, $validator->validate($row));
        }
        $store->classifyFileRows();
        $firstPass = [];
        foreach ($store->rows() as $row) {
            $firstPass[(int) $row['line_number']] = [$row['action'], $row['reason']];
        }
        self::assertSame([
            1 => [null, null],
            2 => ['skip', 'stale_source'],
            3 => ['skip', 'duplicate_in_file'],
            4 => ['skip', 'duplicate_in_file'],
            5 => ['skip', 'missing_field'],
            6 => ['conflict', 'role_conflict_in_file'],
            7 => ['conflict', 'role_conflict_in_file'],
            8 => ['conflict', 'role_conflict_in_file'],
            9 => [null, null],
        ], $firstPass);

        try {
            $store->classifyFileRows();
            self::fail('A second classification should be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('File rows have already been classified.', $exception->getMessage());
        }
        $secondPass = [];
        foreach ($store->rows() as $row) {
            $secondPass[(int) $row['line_number']] = [$row['action'], $row['reason']];
        }
        self::assertSame($firstPass, $secondPass);
        try {
            $newRole = $this->classificationRow(10, 'same@example.com', 'teacher', '2026-08-01T12:00:00');
            $store->append($newRole, $validator->validate($newRole));
            self::fail('Rows cannot be appended after classification.');
        } catch (RuntimeException $exception) {
            self::assertSame('Cannot append rows after file classification.', $exception->getMessage());
        }
    }

    private function classificationRow(
        int $line,
        string $email,
        string $role,
        string $updated,
        string $first = 'Name',
    ): CsvRow {
        $values = [
            'email' => $email,
            'first_name' => $first,
            'last_name' => 'Example',
            'course_code' => 'Course1',
            'role' => $role,
            'starts_at' => '2026-01-01T12:00:00',
            'ends_at' => '2026-12-01T12:00:00',
            'status' => 'active',
            'source_updated_at' => $updated,
        ];
        return new CsvRow(new CsvHeader(array_keys($values)), $line, array_values($values));
    }
}
