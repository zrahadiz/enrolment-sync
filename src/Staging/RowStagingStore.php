<?php

declare(strict_types=1);

namespace App\Staging;

use App\Csv\CsvRow;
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

    /** @var list<list<int|string|null>> */
    private array $pending = [];
    private int $pendingBytes = 0;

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

        $rowPlaceholders = '(' . rtrim(str_repeat('?,', 15), ',') . ')';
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

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(): Generator
    {
        $this->flush();
        $lastLine = 0;
        do {
            $statement = $this->connection()->prepare(
                'SELECT * FROM import_rows WHERE import_job_id = ? AND line_number > ? ORDER BY line_number LIMIT 10'
            );
            $statement->execute([$this->jobId, $lastLine]);
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $lastLine = (int) $row['line_number'];
                $count++;
                yield $row;
            }
            $statement->closeCursor();
        } while ($count === 10);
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
