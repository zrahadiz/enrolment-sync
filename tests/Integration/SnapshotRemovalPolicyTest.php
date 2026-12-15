<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Csv\CsvHeader;
use App\Csv\CsvRow;
use App\Import\SnapshotRemovalPolicy;
use App\Staging\ImportJobRepository;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;

final class SnapshotRemovalPolicyTest extends DatabaseTestCase
{
    public function testInvalidRowsWithholdRemovalsInBothStagingModes(): void
    {
        $jobId = (new ImportJobRepository($this->connection))->create('invalid.csv', str_repeat('a', 64));
        $stores = [RowStagingStore::persistent($this->connection, $jobId), RowStagingStore::temporary()];
        try {
            $header = new CsvHeader(['email']);
            $row = new CsvRow($header, 1, [], true);
            foreach ($stores as $store) {
                $store->append($row, (new RowValidator())->validate($row));
                $store->classifyFileRows();
                self::assertSame('withheld', (new SnapshotRemovalPolicy())->assess($store->rows()));
            }
        } finally {
            foreach ($stores as $store) {
                $store->close();
            }
        }
    }
}
