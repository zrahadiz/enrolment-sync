<?php

declare(strict_types=1);

namespace App\Staging;

use PDO;
use RuntimeException;

final readonly class FileRowClassifier
{
    public function classify(PDO $connection, int $jobId): void
    {
        $guard = $connection->prepare(
            "SELECT 1 FROM import_rows WHERE import_job_id = ? AND action IS NOT NULL
             AND reason NOT IN ('missing_field', 'invalid_email', 'bad_date', 'ends_before_start') LIMIT 1"
        );
        $guard->execute([$jobId]);
        if ($guard->fetchColumn() !== false) {
            throw new RuntimeException('File classification cannot run after database diff classification.');
        }
        $guard->closeCursor();

        // Validation happens first; role conflicts take precedence over duplicate rows.
        $statement = $connection->prepare(
            "WITH eligible AS (
                SELECT line_number, source_updated_at,
                    MIN(role) OVER (PARTITION BY email, course_code) AS min_role,
                    MAX(role) OVER (PARTITION BY email, course_code) AS max_role,
                    ROW_NUMBER() OVER (PARTITION BY email, course_code, role ORDER BY line_number) AS occurrence,
                    FIRST_VALUE(source_updated_at) OVER (
                        PARTITION BY email, course_code, role ORDER BY line_number
                    ) AS first_updated_at
                FROM import_rows
                WHERE import_job_id = ? AND (
                    action IS NULL
                )
            )
            UPDATE import_rows SET
                action = CASE
                    WHEN eligible.min_role <> eligible.max_role THEN 'conflict'
                    WHEN eligible.occurrence > 1 THEN 'skip'
                    ELSE NULL
                END,
                reason = CASE
                    WHEN eligible.min_role <> eligible.max_role THEN 'role_conflict_in_file'
                    WHEN eligible.occurrence > 1 AND eligible.source_updated_at < eligible.first_updated_at
                        THEN 'stale_source'
                    WHEN eligible.occurrence > 1 THEN 'duplicate_in_file'
                    ELSE NULL
                END
            FROM eligible
            WHERE import_rows.import_job_id = ? AND import_rows.line_number = eligible.line_number"
        );
        $statement->execute([$jobId, $jobId]);
    }
}
