<?php

declare(strict_types=1);

namespace App\Import;

use App\Staging\RowStagingStore;
use PDO;
use RuntimeException;

/** Saves a snapshot's removal candidates inside the preview transaction. */
final readonly class SnapshotPreviewBuilder
{
    public function __construct(private PDO $connection)
    {
    }

    public function build(int $jobId, RowStagingStore $store): void
    {
        if ($store->isTemporary() || !$this->connection->inTransaction()) {
            throw new RuntimeException('Snapshot preview requires persistent staging in a transaction.');
        }
        $disposition = (new SnapshotRemovalPolicy())->assess($store->classifications());
        $statement = $this->connection->prepare(
            'INSERT INTO import_snapshot_previews (import_job_id, disposition) VALUES (?, ?)'
        );
        $statement->execute([$jobId, $disposition]);

        $statement = $this->connection->prepare(
            'INSERT INTO import_snapshot_removals
                (import_job_id, enrolment_id, email, first_name, last_name, course_code, role, status,
                 starts_at, ends_at, source_updated_at, person_source_updated_at)
             SELECT ?, e.id, p.email, p.first_name, p.last_name, c.course_code, e.role, e.status,
                e.starts_at, e.ends_at, e.source_updated_at, p.source_updated_at
             FROM enrolments e JOIN people p ON p.id = e.person_id JOIN courses c ON c.id = e.course_id
             WHERE NOT EXISTS (
                SELECT 1 FROM import_rows r
                WHERE r.import_job_id = ? AND r.email = p.email AND r.course_code = c.course_code
             )'
        );
        $statement->execute([$jobId, $jobId]);
    }
}
