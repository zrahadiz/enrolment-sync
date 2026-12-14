<?php

declare(strict_types=1);

namespace App\Diff;

use App\Domain\NormalisedEnrolment;
use DateTimeZone;
use Generator;
use PDO;
use RuntimeException;
use Throwable;

/** Temporary, disposable working data for one diff. */
final class DiffWorkspace
{
    private ?PDO $connection;
    private string $path;

    public function __construct()
    {
        $path = tempnam(sys_get_temp_dir(), 'sync_diff_');
        if ($path === false) {
            throw new RuntimeException('Could not create diff workspace.');
        }
        $this->path = $path;
        try {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('Could not secure diff workspace.');
            }
            $connection = new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $connection->exec('PRAGMA journal_mode = OFF');
            $connection->exec('PRAGMA synchronous = OFF');
            $connection->exec('PRAGMA temp_store = FILE');
            $connection->exec('PRAGMA cache_size = -2048');
            $connection->exec(
                'CREATE TABLE diffs (line INTEGER PRIMARY KEY, email TEXT NOT NULL,
                    action TEXT NOT NULL, reason TEXT NOT NULL, details TEXT NOT NULL)'
            );
            $connection->exec(
                'CREATE TABLE people (email TEXT PRIMARY KEY, line INTEGER NOT NULL, first_name TEXT NOT NULL,
                    last_name TEXT NOT NULL, source_updated_at TEXT NOT NULL, before_json TEXT NOT NULL)'
            );
            $connection->beginTransaction();
            $this->connection = $connection;
        } catch (Throwable $exception) {
            unset($connection);
            unlink($path);
            throw $exception;
        }
    }

    /**
     * @param array{action: string, reason: string, details: array<string, mixed>} $decision
     * @param array<string, mixed> $snapshot
     */
    public function add(int $line, NormalisedEnrolment $incoming, array $decision, array $snapshot): void
    {
        $connection = $this->connection();
        $statement = $connection->prepare(
            'INSERT INTO diffs (line, email, action, reason, details) VALUES (?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $line, $incoming->email, $decision['action'], $decision['reason'],
            json_encode($decision['details'], JSON_THROW_ON_ERROR),
        ]);
        if ($decision['action'] === 'skip') {
            return;
        }

        $before = $snapshot['person_id'] === null ? null : [
            'first_name' => $snapshot['first_name'],
            'last_name' => $snapshot['last_name'],
            'source_updated_at' => $snapshot['person_updated_at'],
        ];
        $statement = $connection->prepare(
            'INSERT INTO people (email, line, first_name, last_name, source_updated_at, before_json)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(email) DO UPDATE SET line = excluded.line, first_name = excluded.first_name,
                last_name = excluded.last_name, source_updated_at = excluded.source_updated_at,
                before_json = excluded.before_json
             WHERE excluded.source_updated_at > people.source_updated_at
                OR (excluded.source_updated_at = people.source_updated_at AND excluded.line < people.line)'
        );
        $statement->execute([
            $incoming->email, $line, $incoming->firstName, $incoming->lastName,
            $incoming->sourceUpdatedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            json_encode($before, JSON_THROW_ON_ERROR),
        ]);
    }

    public function finish(): void
    {
        $this->connection()->commit();
    }

    /** @return Generator<int, array<string, mixed>> */
    public function rows(): Generator
    {
        $last = 0;
        do {
            $statement = $this->connection()->prepare(
                'SELECT d.line, d.action, d.reason, d.details, p.line AS person_line,
                    p.first_name, p.last_name, p.source_updated_at, p.before_json
                 FROM diffs d LEFT JOIN people p ON p.email = d.email
                 WHERE d.line > ? ORDER BY d.line LIMIT 10'
            );
            $statement->execute([$last]);
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $last = (int) $row['line'];
                $count++;
                yield $row;
            }
            $statement->closeCursor();
        } while ($count === 10);
    }

    public function close(): void
    {
        $this->connection = null;
        if (is_file($this->path) && !unlink($this->path)) {
            throw new RuntimeException('Could not remove diff workspace.');
        }
    }

    public function __destruct()
    {
        $this->connection = null;
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }

    private function connection(): PDO
    {
        return $this->connection ?? throw new RuntimeException('Diff workspace is closed.');
    }
}
