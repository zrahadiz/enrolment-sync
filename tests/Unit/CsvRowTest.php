<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Csv\CsvHeader;
use App\Csv\CsvRow;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CsvRowTest extends TestCase
{
    public function testMapsReorderedColumnsAndPreservesExtraRawValues(): void
    {
        $row = new CsvRow(
            new CsvHeader(['notes', 'email', 'first_name']),
            1,
            ['  extra, value  ', ' USER@example.com ', ''],
        );

        self::assertSame(1, $row->line);
        self::assertSame(' USER@example.com ', $row->value('email'));
        self::assertSame('  extra, value  ', $row->value('notes'));
        self::assertSame('', $row->value('first_name'));
        self::assertNull($row->value('missing'));
    }

    public function testRejectsDuplicateHeaders(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CsvHeader(['email', 'email']);
    }

    public function testRejectsNonPositiveDataRecordNumber(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CsvRow(new CsvHeader(['email']), 0, ['a@example.com']);
    }

    public function testRejectsMismatchedColumnCounts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CsvRow(new CsvHeader(['email', 'notes']), 1, ['a@example.com']);
    }
}
