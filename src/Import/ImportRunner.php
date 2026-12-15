<?php

declare(strict_types=1);

namespace App\Import;

use App\Apply\ApplyService;
use App\Apply\ApplyStatus;
use App\Csv\CsvReader;
use App\Database\EnrolmentSnapshotReader;
use App\Diff\DatabaseDiffService;
use App\Staging\ImportJobRepository;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;
use PDO;
use Throwable;

final readonly class ImportRunner
{
    public function __construct(private PDO $connection)
    {
    }

    public function run(string $path, bool $dryRun, bool $confirmEmptySnapshot = false): ImportResult
    {
        [$store, $jobId, $snapshotPreview] = $this->stage($path, $dryRun, basename($path));
        try {
            if (!$dryRun) {
                if ($jobId === null) {
                    throw new ImportException('Import job could not be created.');
                }
                $result = (new ApplyService($this->connection))->apply($jobId, $confirmEmptySnapshot);
                if ($result->status !== ApplyStatus::Applied) {
                    throw new ImportException('The preview is outdated; run the import again.');
                }
            }
            return new ImportResult($store, $snapshotPreview);
        } catch (Throwable $exception) {
            $store->close();
            throw $exception;
        }
    }

    public function preview(string $path, string $filename): int
    {
        [$store, $jobId] = $this->stage($path, false, $filename);
        try {
            if ($jobId === null) {
                throw new ImportException('Import job could not be created.');
            }
            return $jobId;
        } finally {
            $store->close();
        }
    }

    /** @return array{RowStagingStore, ?int, ?array{status: string, total: int}} */
    private function stage(string $path, bool $dryRun, string $filename): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportException('CSV file is missing or unreadable.');
        }
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new ImportException('CSV file could not be read.');
        }
        if ($this->connection->inTransaction()) {
            throw new ImportException('Import requires a connection without an active transaction.');
        }

        $store = null;
        try {
            $this->connection->beginTransaction();
            $this->connection->exec($dryRun
                ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY'
                : 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            $jobId = null;
            if ($dryRun) {
                $store = RowStagingStore::temporary();
            } else {
                $jobId = (new ImportJobRepository($this->connection))->create($filename, $hash);
                $store = RowStagingStore::persistent($this->connection, $jobId);
            }

            $validator = new RowValidator();
            foreach ((new CsvReader())->read($path) as $row) {
                $store->append($row, $validator->validate($row));
            }
            $finalHash = @hash_file('sha256', $path);
            if ($finalHash === false || !hash_equals($hash, $finalHash)) {
                throw new ImportException('CSV file changed or became unreadable during import.');
            }

            $store->classifyFileRows();
            $snapshot = new EnrolmentSnapshotReader($this->connection);
            (new DatabaseDiffService())->classify($store, $snapshot);
            $snapshotPreview = null;
            if ($jobId !== null) {
                (new SnapshotPreviewBuilder($this->connection))->build($jobId, $store);
            } else {
                $snapshotPreview = (new DryRunSnapshotPreview($this->connection))->summarize($store, $snapshot);
            }
            if ($dryRun) {
                $this->connection->rollBack();
            } else {
                $this->connection->commit();
            }

            return [$store, $jobId, $snapshotPreview];
        } catch (Throwable $exception) {
            $this->rollback();
            if ($store !== null) {
                $store->close();
            }
            throw $exception;
        }
    }

    private function rollback(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->rollBack();
        }
    }
}
