<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Csv\CsvReadException;
use App\Csv\CsvReader;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const ROW = 'a@example.com,A,B,C,student,2026-01-01,2026-01-02,active,2026-01-01';

    public function testReadsReorderedHeadersBomQuotesMultilineAndExtraColumn(): void
    {
        $content = "\xEF\xBB\xBFnotes," . self::HEADER . "\r\n"
            . '"first,""quoted""' . "\n\n" . 'last",' . self::ROW . "\r\n";
        $rows = $this->readContent($content);

        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]->line);
        self::assertSame("first,\"quoted\"\n\nlast", $rows[0]->value('notes'));
        self::assertSame('a@example.com', $rows[0]->value('email'));
    }

    public function testBlankRecordsPreserveNumbersAndWhitespaceAndContinue(): void
    {
        $rows = $this->readContent(self::HEADER . "\n\n\n \t \n" . self::ROW . "\n");

        self::assertCount(4, $rows);
        self::assertSame([1, 2, 3, 4], array_map(static fn ($row) => $row->line, $rows));
        self::assertTrue($rows[0]->isBlank);
        self::assertTrue($rows[1]->isBlank);
        self::assertSame([], $rows[0]->values);
        self::assertTrue($rows[2]->isBlank);
        self::assertSame([" \t "], $rows[2]->values);
        self::assertNull($rows[2]->value('email'));
        self::assertFalse($rows[3]->isBlank);
        self::assertSame('a@example.com', $rows[3]->value('email'));
    }

    public function testTrailingNewlineDoesNotCreateARecord(): void
    {
        self::assertCount(1, $this->readContent(self::HEADER . "\n" . self::ROW . "\n"));
        self::assertCount(1, $this->readContent(self::HEADER . "\r\n" . self::ROW . "\r\n"));
        self::assertCount(1, $this->readContent(self::HEADER . "\n" . self::ROW));
        self::assertCount(0, $this->readContent(self::HEADER . "\n"));
    }

    public function testRecordAtLimitIsAcceptedAndOneByteOverIsRejected(): void
    {
        $limit = 128;
        $row = self::ROW . str_repeat('x', $limit - strlen(self::ROW) - 2);
        self::assertCount(1, $this->readContent(self::HEADER . "\n" . $row . "\r\n", $limit));

        $this->expectException(CsvReadException::class);
        $this->expectExceptionMessage('record 1 exceeds');
        $this->readContent(self::HEADER . "\n" . $row . "x\r\n", $limit);
    }

    public function testOversizedUnclosedQuotedRecordStopsAtLimit(): void
    {
        $this->expectException(CsvReadException::class);
        $this->expectExceptionMessage('record 2 exceeds');
        $this->readContent(self::HEADER . "\n" . self::ROW . "\n\"" . str_repeat("x\n", 100), 128);
    }

    public function testRejectsUnclosedQuoteBelowLimit(): void
    {
        $this->expectException(CsvReadException::class);
        $this->expectExceptionMessage('Unclosed CSV quote at record 1');
        $this->readContent(self::HEADER . "\n\"unfinished\n");
    }

    public function testRejectsQuotesInUnquotedFields(): void
    {
        $this->expectException(CsvReadException::class);
        $this->expectExceptionMessage('Malformed CSV quoting at record 1');
        $this->readContent(self::HEADER . "\nabc\"def\n");
    }

    public function testRejectsTextAfterClosingQuote(): void
    {
        $this->expectException(CsvReadException::class);
        $this->expectExceptionMessage('Malformed CSV quoting at record 1');
        $this->readContent(self::HEADER . "\n\"abc\"def\n");
    }

    public function testBomAndHeaderTerminatorCountTowardRecordLimit(): void
    {
        $limit = strlen(self::HEADER) + 3;
        self::assertCount(0, $this->readContent("\xEF\xBB\xBF" . self::HEADER, $limit));

        $this->expectException(CsvReadException::class);
        $this->expectExceptionMessage('record 0 exceeds');
        $this->readContent("\xEF\xBB\xBF" . self::HEADER . "\n", $limit);
    }

    public function testRejectsWrongColumnCount(): void
    {
        $this->expectException(CsvReadException::class);
        $this->expectExceptionMessage('record 1 has an incorrect column count');
        $this->readContent(self::HEADER . "\n" . self::ROW . ",extra\n");
    }

    public function testRejectsMissingOrDuplicateHeaders(): void
    {
        foreach (['email', self::HEADER . ',email', ''] as $header) {
            try {
                $this->readContent($header . "\n");
                self::fail('Invalid header must fail.');
            } catch (CsvReadException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testRejectsMissingFileAndInvalidLimit(): void
    {
        try {
            iterator_to_array((new CsvReader())->read(__DIR__ . '/missing-file.csv'));
            self::fail('Missing file must fail.');
        } catch (CsvReadException $exception) {
            self::assertStringContainsString('missing or unreadable', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        new CsvReader(0);
    }

    public function testLargeInputIsConsumedOneRowAtATime(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_reader_');
        self::assertNotFalse($path);
        $file = fopen($path, 'wb');
        self::assertNotFalse($file);
        try {
            fwrite($file, self::HEADER . "\n");
            for ($i = 0; $i < 200000; $i++) {
                fwrite($file, self::ROW . "\n");
            }
            fclose($file);
            $count = 0;
            foreach ((new CsvReader())->read($path) as $row) {
                $count++;
            }
            self::assertSame(200000, $count);
            self::assertSame(200000, $row->line);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            unlink($path);
        }
    }

    /**
     * @return list<\App\Csv\CsvRow>
     */
    private function readContent(string $content, int $limit = 1048576): array
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_reader_');
        self::assertNotFalse($path);
        try {
            self::assertNotFalse(file_put_contents($path, $content));
            return array_values(iterator_to_array((new CsvReader($limit))->read($path)));
        } finally {
            unlink($path);
        }
    }
}
