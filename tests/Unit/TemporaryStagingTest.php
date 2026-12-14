<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Csv\CsvHeader;
use App\Csv\CsvRow;
use App\Staging\RawRowCodec;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;
use PDO;
use PHPUnit\Framework\TestCase;
use PDOException;
use RuntimeException;

final class TemporaryStagingTest extends TestCase
{
    public function testRawRowEncodingRoundTripsInvalidBytesAndBlankRows(): void
    {
        $codec = new RawRowCodec();
        $row = new CsvRow(new CsvHeader(['email', "extra\xFF"]), 3, ["a\0b", "\xFF"]);
        $restored = $codec->decode(3, $codec->encode($row));
        self::assertSame($row->header->columns, $restored->header->columns);
        self::assertSame($row->values, $restored->values);
        $blank = new CsvRow(new CsvHeader(['email']), 4, [" \t"], true);
        $restoredBlank = $codec->decode(4, $codec->encode($blank));
        self::assertTrue($restoredBlank->isBlank);
        self::assertSame([" \t"], $restoredBlank->values);
    }

    public function testTemporaryStoreBatchesRowsAndCleansUp(): void
    {
        $directory = sys_get_temp_dir() . '/sync_test_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $store = null;
        try {
            $store = RowStagingStore::temporary($directory);
            $paths = glob($directory . '/sync_stage_*');
            self::assertIsArray($paths);
            self::assertCount(1, $paths);
            self::assertSame(0600, fileperms($paths[0]) & 0777);

            $header = new CsvHeader(['email']);
            $validator = new RowValidator();
            for ($line = 1; $line <= 115; $line++) {
                $row = new CsvRow($header, $line, ['not-an-email']);
                $store->append($row, $validator->validate($row));
            }
            $count = 0;
            foreach ($store->rows() as $stored) {
                $count++;
                self::assertSame($count, (int) $stored['line_number']);
                self::assertSame('skip', $stored['action']);
                self::assertSame('missing_field', $stored['reason']);
            }
            self::assertSame(115, $count);
            $store->close();
            self::assertFileDoesNotExist($paths[0]);
            $this->expectException(RuntimeException::class);
            $store->flush();
        } finally {
            if ($store !== null) {
                $store->close();
            }
            rmdir($directory);
        }
    }

    public function testDestructorRemovesTemporaryFile(): void
    {
        $directory = sys_get_temp_dir() . '/sync_test_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            $store = RowStagingStore::temporary($directory);
            $paths = glob($directory . '/sync_stage_*');
            self::assertIsArray($paths);
            self::assertCount(1, $paths);
            unset($store);
            self::assertFileDoesNotExist($paths[0]);
        } finally {
            rmdir($directory);
        }
    }

    public function testCleanupAfterAStagingFailure(): void
    {
        $directory = sys_get_temp_dir() . '/sync_test_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $store = null;
        try {
            $store = RowStagingStore::temporary($directory);
            $paths = glob($directory . '/sync_stage_*');
            self::assertIsArray($paths);
            self::assertCount(1, $paths);
            $row = new CsvRow(new CsvHeader(['email']), 1, ['invalid']);
            $result = (new RowValidator())->validate($row);
            $store->append($row, $result);
            $store->append($row, $result);
            try {
                $store->flush();
                self::fail('Duplicate record numbers must fail.');
            } catch (PDOException) {
                $store->close();
                self::assertFileDoesNotExist($paths[0]);
            }
        } finally {
            if ($store !== null) {
                $store->close();
            }
            rmdir($directory);
        }
    }

    public function testLargeRowsFlushBeforeTheByteLimitIsExceeded(): void
    {
        $directory = sys_get_temp_dir() . '/sync_test_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $store = null;
        try {
            $store = RowStagingStore::temporary($directory);
            $paths = glob($directory . '/sync_stage_*');
            self::assertIsArray($paths);
            self::assertCount(1, $paths);
            $header = new CsvHeader(['email']);
            $validator = new RowValidator();
            for ($line = 1; $line <= 2; $line++) {
                $row = new CsvRow($header, $line, [str_repeat('a', 800000)]);
                $store->append($row, $validator->validate($row));
            }

            $observer = new PDO('sqlite:' . $paths[0]);
            $statement = $observer->query('SELECT COUNT(*) FROM import_rows');
            self::assertNotFalse($statement);
            self::assertSame(1, (int) $statement->fetchColumn());
            $statement->closeCursor();
            $observer = null;
            $store->flush();
            self::assertCount(2, iterator_to_array($store->rows()));
        } finally {
            if ($store !== null) {
                $store->close();
            }
            rmdir($directory);
        }
    }
}
