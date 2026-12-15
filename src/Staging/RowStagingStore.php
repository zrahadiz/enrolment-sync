<?php

declare(strict_types=1);

namespace App\Staging;

use App\Csv\CsvRow;
use App\Database\EnrolmentSnapshotReader;
use App\Domain\ImportAction;
use App\Validation\ValidationResult;
use Generator;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class RowStagingStore
{
    private const MAX_BATCH_ROWS = 50;
    private const MAX_BATCH_BYTES = 2097152;
    private const INSERT_COLUMN_COUNT = 15;
    private const MAX_DIFF_BATCH_ROWS = 200;
    private const ROW_PAGE_SIZE = 10;

    /** @var list<list<int|string|null>> */
    private array $pending = [];
    private int $pendingBytes = 0;
    private bool $classified = false;
    private bool $diffed = false;
    private bool $diffInProgress = false;
    private ?int $baseRevision = null;

    private function __construct(
        private ?PDO $connection,
        private readonly int $jobId,
        private readonly ?string $temporaryPath,
        private readonly RawRowCodec $codec = new RawRowCodec(),
    ) {
    }

    public static function persistent(PDO $connection, int $jobId): self
    {
        if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $jobId < 1) {
            throw new InvalidArgumentException('Persistent staging requires PostgreSQL and a positive job ID.');
        }
        return new self($connection, $jobId, null);
    }

    public static function temporary(?string $directory = null): self
    {
        $directory ??= sys_get_temp_dir();
        $path = tempnam($directory, 'sync_stage_');
        if ($path === false) {
            throw new RuntimeException('Could not create temporary staging file.');
        }

        try {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('Could not secure temporary staging file.');
            }
            $connection = new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $connection->exec('PRAGMA journal_mode = MEMORY');
            $connection->exec('PRAGMA cache_size = -2048');
            $connection->exec('PRAGMA temp_store = FILE');
            $connection->exec(
                'CREATE TABLE import_rows (
                    import_job_id INTEGER NOT NULL, line_number INTEGER NOT NULL, raw_data TEXT NOT NULL,
                    email TEXT, first_name TEXT, last_name TEXT, course_code TEXT, role TEXT,
                    starts_at TEXT, ends_at TEXT, status TEXT, source_updated_at TEXT,
                    action TEXT, reason TEXT, validation_errors TEXT NOT NULL,
                    change_details TEXT NOT NULL DEFAULT \'{}\',
                    PRIMARY KEY (import_job_id, line_number)
                )'
            );
            $connection->exec(
                'CREATE INDEX idx_import_rows_identity '
                . 'ON import_rows (import_job_id, email, course_code, role, line_number)'
            );
            return new self($connection, 1, $path);
        } catch (Throwable $exception) {
            unset($connection);
            unlink($path);
            throw $exception;
        }
    }

    public function append(CsvRow $row, ValidationResult $result): void
    {
        $this->connection();
        if ($this->classified) {
            throw new RuntimeException('Cannot append rows after file classification.');
        }
        if ($row->line !== $result->line) {
            throw new InvalidArgumentException('Row and validation result numbers must match.');
        }

        $enrolment = $result->enrolment;
        $errors = array_map(static fn ($error) => [
            'field' => $error->field,
            'reason' => $error->reason->value,
            'message' => $error->message,
        ], $result->errors);
        $item = [
            $this->jobId, $row->line, $this->codec->encode($row),
            $enrolment?->email, $enrolment?->firstName, $enrolment?->lastName,
            $enrolment?->courseCode, $enrolment?->role,
            $enrolment?->startsAt->format('Y-m-d\TH:i:s.uP'),
            $enrolment?->endsAt->format('Y-m-d\TH:i:s.uP'),
            $enrolment?->status, $enrolment?->sourceUpdatedAt->format('Y-m-d\TH:i:s.uP'),
            $result->isValid() ? null : ImportAction::Skip->value,
            $result->isValid() ? null : $result->primaryReason()->value,
            json_encode($errors, JSON_THROW_ON_ERROR),
        ];
        $size = array_sum(array_map(static fn ($value) => is_string($value) ? strlen($value) : 0, $item));
        if ($this->pending !== [] && $this->pendingBytes + $size > self::MAX_BATCH_BYTES) {
            $this->flush();
        }
        $this->pending[] = $item;
        $this->pendingBytes += $size;
        if (count($this->pending) >= self::MAX_BATCH_ROWS) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $connection = $this->connection();
        if ($this->pending === []) {
            return;
        }

        $rowPlaceholders = '(' . rtrim(str_repeat('?,', self::INSERT_COLUMN_COUNT), ',') . ')';
        $placeholders = implode(', ', array_fill(0, count($this->pending), $rowPlaceholders));
        $statement = $connection->prepare(
            'INSERT INTO import_rows (import_job_id, line_number, raw_data, email, first_name, last_name, '
            . 'course_code, role, starts_at, ends_at, status, source_updated_at, action, reason, validation_errors) '
            . 'VALUES ' . $placeholders
        );
        $parameters = [];
        foreach ($this->pending as $item) {
            array_push($parameters, ...$item);
        }
        $statement->execute($parameters);
        $this->pending = [];
        $this->pendingBytes = 0;
    }

    public function classifyFileRows(): void
    {
        if ($this->classified) {
            throw new RuntimeException('File rows have already been classified.');
        }
        $this->flush();
        $connection = $this->connection();
        (new FileRowClassifier())->classify($connection, $this->jobId);
        $this->classified = true;
    }

    public function isTemporary(): bool
    {
        return $this->temporaryPath !== null;
    }

    public function requireFileClassification(): void
    {
        $this->connection();
        if (!$this->classified) {
            throw new RuntimeException('File rows must be classified before the database diff.');
        }
        if ($this->diffed) {
            throw new RuntimeException('Database diff has already been calculated.');
        }
    }

    public function setBaseRevision(int $revision): void
    {
        $this->requireDiffInProgress();
        if ($revision < 0) {
            throw new InvalidArgumentException('Base revision cannot be negative.');
        }
        if (!$this->isTemporary()) {
            $statement = $this->connection()->prepare(
                "UPDATE import_jobs SET base_revision = ? WHERE id = ? AND status = 'pending'"
            );
            $statement->execute([$revision, $this->jobId]);
            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Import job is not available for preview.');
            }
        }
        $this->baseRevision = $revision;
    }

    public function baseRevision(): ?int
    {
        return $this->baseRevision;
    }

    public function finishDiff(): void
    {
        $this->requireDiffInProgress();
        if (!$this->isTemporary()) {
            $statement = $this->connection()->prepare(
                "UPDATE import_jobs SET status = 'previewed' WHERE id = ? AND status = 'pending' AND base_revision = ?"
            );
            $statement->execute([$this->jobId, $this->baseRevision]);
            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Import job could not be marked as previewed.');
            }
        }
        $this->connection()->exec('RELEASE SAVEPOINT sync_database_diff');
        $this->diffInProgress = false;
        $this->diffed = true;
    }

    public function beginDiff(EnrolmentSnapshotReader $snapshot): void
    {
        $this->requireFileClassification();
        if ($this->diffInProgress) {
            throw new RuntimeException('Database diff is already in progress.');
        }
        if ($this->isTemporary()) {
            $snapshot->requireReadOnly();
        } elseif (!$snapshot->usesConnection($this->connection())) {
            throw new InvalidArgumentException('Persistent diff must use the snapshot connection.');
        }
        $this->connection()->exec('SAVEPOINT sync_database_diff');
        $this->diffInProgress = true;
    }

    public function rollbackDiff(): void
    {
        if (!$this->diffInProgress) {
            return;
        }
        $this->connection()->exec('ROLLBACK TO SAVEPOINT sync_database_diff');
        $this->connection()->exec('RELEASE SAVEPOINT sync_database_diff');
        $this->diffInProgress = false;
        $this->baseRevision = null;
    }

    private function requireDiffInProgress(): void
    {
        $this->requireFileClassification();
        if (!$this->diffInProgress) {
            throw new RuntimeException('Database diff is not in progress.');
        }
    }

    /**
     * @param list<array{line: int, action: string, reason: string, details: array<string, mixed>}> $diffs
     */
    public function writeDiffs(array $diffs): void
    {
        $this->requireDiffInProgress();
        if ($diffs === []) {
            return;
        }
        if (count($diffs) > self::MAX_DIFF_BATCH_ROWS) {
            throw new InvalidArgumentException('A diff batch can contain at most 200 rows.');
        }

        $connection = $this->connection();
        $jsonType = $connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? 'jsonb' : 'text';
        $row = '(CAST(? AS bigint), CAST(? AS text), CAST(? AS text), CAST(? AS ' . $jsonType . '))';
        $values = implode(', ', array_fill(0, count($diffs), $row));
        $parameters = [];
        foreach ($diffs as $diff) {
            $parameters[] = $diff['line'];
            $parameters[] = $diff['action'];
            $parameters[] = $diff['reason'];
            $parameters[] = json_encode($diff['details'], JSON_THROW_ON_ERROR);
        }
        $parameters[] = $this->jobId;
        $statement = $connection->prepare(
            'WITH changes (line_number, action, reason, details) AS (VALUES ' . $values . ')
             UPDATE import_rows SET action = changes.action, reason = changes.reason, change_details = changes.details
             FROM changes WHERE import_rows.import_job_id = ? AND import_rows.line_number = changes.line_number
                AND import_rows.action IS NULL'
        );
        $statement->execute($parameters);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(): Generator
    {
        $this->flush();
        $lastLine = 0;
        do {
            $statement = $this->connection()->prepare(
                'SELECT * FROM import_rows WHERE import_job_id = ? AND line_number > ? ORDER BY line_number LIMIT '
                . self::ROW_PAGE_SIZE
            );
            $statement->execute([$this->jobId, $lastLine]);
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $lastLine = (int) $row['line_number'];
                $count++;
                yield $row;
            }
            $statement->closeCursor();
        } while ($count === self::ROW_PAGE_SIZE);
    }

    /** @return Generator<int, array{action: mixed, reason: mixed}> */
    public function classifications(): Generator
    {
        if (!$this->diffed) {
            throw new RuntimeException('Snapshot safety requires a completed database diff.');
        }
        $statement = $this->connection()->prepare(
            'SELECT DISTINCT action, reason FROM import_rows WHERE import_job_id = ?'
        );
        $statement->execute([$this->jobId]);
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield ['action' => $row['action'], 'reason' => $row['reason']];
        }
        $statement->closeCursor();
    }

    public function containsIdentity(string $email, string $courseCode): bool
    {
        if (!$this->diffed) {
            throw new RuntimeException('Snapshot lookup requires a completed database diff.');
        }
        $statement = $this->connection()->prepare(
            'SELECT 1 FROM import_rows WHERE import_job_id = ? AND email = ? AND course_code = ? LIMIT 1'
        );
        $statement->execute([$this->jobId, $email, $courseCode]);
        return $statement->fetchColumn() !== false;
    }

    public function close(): void
    {
        $this->pending = [];
        $this->pendingBytes = 0;
        $this->connection = null;
        if ($this->temporaryPath !== null && is_file($this->temporaryPath) && !unlink($this->temporaryPath)) {
            throw new RuntimeException('Could not remove temporary staging file.');
        }
    }

    public function __destruct()
    {
        if ($this->temporaryPath !== null) {
            $this->connection = null;
            if (is_file($this->temporaryPath)) {
                @unlink($this->temporaryPath);
            }
        }
    }

    private function connection(): PDO
    {
        return $this->connection ?? throw new RuntimeException('Staging store is closed.');
    }
}
