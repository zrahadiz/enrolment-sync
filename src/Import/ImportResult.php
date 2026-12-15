<?php

declare(strict_types=1);

namespace App\Import;

use App\Staging\RowStagingStore;
use Generator;
use RuntimeException;
use Throwable;

final readonly class ImportResult
{
    /** @param ?array{status: string, total: int} $snapshotPreview */
    public function __construct(private RowStagingStore $store, public ?array $snapshotPreview = null)
    {
    }

    /** @return Generator<int, array{line: int, action: string, reason: string}> */
    public function rows(): Generator
    {
        foreach ($this->store->rows() as $row) {
            if (!is_string($row['action']) || !is_string($row['reason'])) {
                throw new RuntimeException('Import result is incomplete.');
            }
            yield ['line' => (int) $row['line_number'], 'action' => $row['action'], 'reason' => $row['reason']];
        }
    }

    public function close(): void
    {
        $this->store->close();
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Explicit close reports cleanup errors; destruction is best effort.
        }
    }
}
