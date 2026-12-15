<?php

declare(strict_types=1);

namespace App\Apply;

use App\Import\SnapshotRemovalPolicy;
use Generator;
use PDO;
use RuntimeException;

/** Checks and removes the enrolments captured by the preview. */
final readonly class SnapshotRemovalWriter
{
    public function __construct(private PDO $connection)
    {
    }

    public function disposition(int $jobId): ?string
    {
        $statement = $this->connection->prepare(
            'SELECT disposition FROM import_snapshot_previews WHERE import_job_id = ?'
        );
        $statement->execute([$jobId]);
        $stored = $statement->fetchColumn();
        if (!is_string($stored)) {
            return null;
        }
        return $stored === (new SnapshotRemovalPolicy())->assess($this->classifications($jobId)) ? $stored : null;
    }

    public function matchesPreview(int $jobId): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM import_snapshot_removals s
             LEFT JOIN enrolments e ON e.id = s.enrolment_id
             LEFT JOIN people p ON p.id = e.person_id
             LEFT JOIN courses c ON c.id = e.course_id
             WHERE s.import_job_id = ? AND (
                e.id IS NULL OR s.email IS DISTINCT FROM p.email
                OR s.first_name IS DISTINCT FROM p.first_name OR s.last_name IS DISTINCT FROM p.last_name
                OR s.person_source_updated_at IS DISTINCT FROM p.source_updated_at
                OR s.course_code IS DISTINCT FROM c.course_code OR s.role IS DISTINCT FROM e.role
                OR s.status IS DISTINCT FROM e.status OR s.starts_at IS DISTINCT FROM e.starts_at
                OR s.ends_at IS DISTINCT FROM e.ends_at OR s.source_updated_at IS DISTINCT FROM e.source_updated_at
                OR EXISTS (SELECT 1 FROM import_rows r WHERE r.import_job_id = s.import_job_id
                    AND r.email = p.email AND r.course_code = c.course_code)
             ) LIMIT 1'
        );
        $statement->execute([$jobId]);
        if ($statement->fetchColumn() !== false) {
            return false;
        }
        $statement = $this->connection->prepare(
            'SELECT 1 FROM enrolments e JOIN people p ON p.id = e.person_id
             JOIN courses c ON c.id = e.course_id
             WHERE NOT EXISTS (SELECT 1 FROM import_rows r WHERE r.import_job_id = ?
                AND r.email = p.email AND r.course_code = c.course_code)
             AND NOT EXISTS (SELECT 1 FROM import_snapshot_removals s
                WHERE s.import_job_id = ? AND s.enrolment_id = e.id) LIMIT 1'
        );
        $statement->execute([$jobId, $jobId]);
        return $statement->fetchColumn() === false;
    }

    public function remove(int $jobId): int
    {
        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM import_snapshot_removals WHERE import_job_id = ?'
        );
        $statement->execute([$jobId]);
        $expected = (int) $statement->fetchColumn();
        $statement = $this->connection->prepare(
            'DELETE FROM enrolments e USING import_snapshot_removals s
             WHERE s.import_job_id = ? AND e.id = s.enrolment_id
                AND e.role = s.role AND e.status = s.status AND e.starts_at = s.starts_at
                AND e.ends_at = s.ends_at AND e.source_updated_at = s.source_updated_at'
        );
        $statement->execute([$jobId]);
        $removed = $statement->rowCount();
        if ($removed !== $expected) {
            throw new RuntimeException('Enrolments changed after the preview.');
        }
        return $removed;
    }

    /** @return Generator<int, array{action: mixed, reason: mixed}> */
    private function classifications(int $jobId): Generator
    {
        $statement = $this->connection->prepare(
            'SELECT DISTINCT action, reason FROM import_rows WHERE import_job_id = ?'
        );
        $statement->execute([$jobId]);
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield ['action' => $row['action'], 'reason' => $row['reason']];
        }
    }
}
