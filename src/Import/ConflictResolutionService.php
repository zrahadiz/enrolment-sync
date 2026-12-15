<?php

declare(strict_types=1);

namespace App\Import;

use App\Database\EnrolmentSnapshotReader;
use App\Diff\DatabaseDiffService;
use App\Staging\RowStagingStore;
use PDO;
use Throwable;

final readonly class ConflictResolutionService
{
    public function __construct(private PDO $connection)
    {
    }

    /** @return array<string, mixed>|null */
    public function next(int $jobId, int $page = 1): ?array
    {
        $statement = $this->connection->prepare(
            "SELECT r.email, r.course_code, MIN(r.line_number) AS group_line, COUNT(*) AS total
             FROM import_rows r WHERE r.import_job_id = ? AND r.action = 'conflict'
               AND r.reason = 'role_conflict_in_file'
               AND NOT EXISTS (
                   SELECT 1 FROM import_conflict_resolutions c
                   JOIN import_rows chosen ON chosen.import_job_id = c.import_job_id
                     AND chosen.line_number = c.selected_line_number
                   WHERE c.import_job_id = r.import_job_id AND chosen.email = r.email
                     AND chosen.course_code = r.course_code
               )
             GROUP BY r.email, r.course_code ORDER BY MIN(r.line_number) LIMIT 1"
        );
        $statement->execute([$jobId]);
        $group = $statement->fetch(PDO::FETCH_ASSOC);
        if ($group === false) {
            return null;
        }
        $statement = $this->connection->prepare(
            "SELECT line_number AS line, first_name, last_name, role, status, starts_at, ends_at, source_updated_at
             FROM import_rows WHERE import_job_id = ? AND email = ? AND course_code = ?
               AND action = 'conflict' AND reason = 'role_conflict_in_file'
             ORDER BY line_number LIMIT 10 OFFSET ?"
        );
        $statement->execute([$jobId, $group['email'], $group['course_code'], ($page - 1) * 10]);
        return [
            'group_line' => (int) $group['group_line'], 'email' => $group['email'],
            'course_code' => $group['course_code'], 'total' => (int) $group['total'],
            'page' => $page, 'limit' => 10, 'rows' => $statement->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /** Returns true when another group needs a choice. */
    public function resolve(int $jobId, int $groupLine, int $selectedLine): bool
    {
        $this->connection->beginTransaction();
        try {
            $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $statement = $this->connection->prepare('SELECT status FROM import_jobs WHERE id = ? FOR UPDATE');
            $statement->execute([$jobId]);
            $status = $statement->fetchColumn();
            if ($status === false) {
                throw new ConflictResolutionException('Import not found.', 404);
            }
            if ($status !== 'previewed') {
                throw new ConflictResolutionException('Import does not have an editable preview.', 409);
            }
            $group = $this->next($jobId);
            if ($group === null || $group['group_line'] !== $groupLine) {
                throw new ConflictResolutionException('This conflict has changed. Refresh and try again.', 409);
            }
            $statement = $this->connection->prepare(
                "SELECT 1 FROM import_rows WHERE import_job_id = ? AND line_number = ? AND email = ?
                 AND course_code = ? AND action = 'conflict' AND reason = 'role_conflict_in_file'"
            );
            $statement->execute([$jobId, $selectedLine, $group['email'], $group['course_code']]);
            if ($statement->fetchColumn() === false) {
                throw new ConflictResolutionException('Choose a row from this conflict.', 409);
            }
            $statement = $this->connection->prepare(
                'INSERT INTO import_conflict_resolutions (import_job_id, group_line_number, selected_line_number)
                 VALUES (?, ?, ?)'
            );
            $statement->execute([$jobId, $groupLine, $selectedLine]);
            $remaining = $this->next($jobId) !== null;
            if (!$remaining) {
                $this->recalculate($jobId);
            }
            $this->connection->commit();
            return $remaining;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function recalculate(int $jobId): void
    {
        $statement = $this->connection->prepare(
            "UPDATE import_jobs SET status = 'pending', base_revision = NULL WHERE id = ?"
        );
        $statement->execute([$jobId]);
        $statement = $this->connection->prepare(
            "UPDATE import_rows SET action = NULL, reason = NULL, change_details = '{}'::jsonb
             WHERE import_job_id = ? AND validation_errors = '[]'::jsonb"
        );
        $statement->execute([$jobId]);
        $store = RowStagingStore::persistent($this->connection, $jobId);
        $store->classifyFileRows();
        $statement = $this->connection->prepare(
            "UPDATE import_rows r SET action = NULL, reason = NULL FROM import_conflict_resolutions c
             WHERE c.import_job_id = ? AND r.import_job_id = c.import_job_id
               AND r.line_number = c.selected_line_number AND r.action = 'conflict'"
        );
        $statement->execute([$jobId]);
        $statement = $this->connection->prepare(
            "UPDATE import_rows SET change_details = jsonb_build_object(
                'explanation', 'Not selected during conflict resolution.'
             )
             WHERE import_job_id = ? AND action = 'conflict' AND reason = 'role_conflict_in_file'"
        );
        $statement->execute([$jobId]);
        (new DatabaseDiffService())->classify($store, new EnrolmentSnapshotReader($this->connection));
        $store->close();
    }
}
