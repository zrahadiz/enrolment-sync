<?php

declare(strict_types=1);

namespace App\Import;

use App\Database\EnrolmentSnapshotReader;
use App\Staging\RowStagingStore;
use PDO;
use RuntimeException;

/** Counts unmatched enrolments without persisting dry-run results in PostgreSQL. */
final readonly class DryRunSnapshotPreview
{
    public function __construct(private PDO $connection)
    {
    }

    /** @return array{status: string, total: int} */
    public function summarize(RowStagingStore $store, EnrolmentSnapshotReader $snapshot): array
    {
        if (!$store->isTemporary() || !$snapshot->usesConnection($this->connection)) {
            throw new RuntimeException('Dry-run snapshot requires temporary staging and the snapshot connection.');
        }
        $snapshot->requireReadOnly();
        $status = (new SnapshotRemovalPolicy())->assess($store->classifications());
        $lastId = 0;
        $total = 0;
        do {
            $statement = $this->connection->prepare(
                'SELECT e.id, p.email, c.course_code FROM enrolments e
                 JOIN people p ON p.id = e.person_id JOIN courses c ON c.id = e.course_id
                 WHERE e.id > ? ORDER BY e.id LIMIT 10'
            );
            $statement->execute([$lastId]);
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $lastId = (int) $row['id'];
                $count++;
                if (!$store->containsIdentity($row['email'], $row['course_code'])) {
                    $total++;
                }
            }
            $statement->closeCursor();
        } while ($count === 10);
        return ['status' => $status, 'total' => $total];
    }
}
