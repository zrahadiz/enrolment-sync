<?php

declare(strict_types=1);

namespace App\Apply;

use PDO;
use RuntimeException;

/** Executes set-based writes inside the transaction owned by ApplyService. */
final readonly class ApplyWriter
{
    public function __construct(private PDO $connection)
    {
    }

    public function matchesPreview(int $jobId): bool
    {
        $statement = $this->connection->prepare(
            "SELECT 1 FROM import_rows r
             LEFT JOIN people p ON p.email = r.email
             LEFT JOIN courses c ON c.course_code = r.course_code
             LEFT JOIN enrolments e ON e.person_id = p.id AND e.course_id = c.id
             WHERE r.import_job_id = ? AND (
                r.action IS NULL OR (
                    r.action IN ('create', 'update', 'unchanged') AND (
                        jsonb_typeof(r.change_details->'enrolment') IS DISTINCT FROM 'object'
                        OR r.change_details->'enrolment'->'before' IS NULL
                        OR jsonb_typeof(r.change_details->'enrolment'->'after') IS DISTINCT FROM 'object'
                        OR r.role IS DISTINCT FROM r.change_details->'enrolment'->'after'->>'role'
                        OR r.status IS DISTINCT FROM r.change_details->'enrolment'->'after'->>'status'
                        OR r.starts_at IS DISTINCT FROM
                            (r.change_details->'enrolment'->'after'->>'starts_at')::timestamptz
                        OR r.ends_at IS DISTINCT FROM
                            (r.change_details->'enrolment'->'after'->>'ends_at')::timestamptz
                        OR r.source_updated_at IS DISTINCT FROM
                            (r.change_details->'enrolment'->'after'->>'source_updated_at')::timestamptz
                        OR ((r.action = 'create') IS DISTINCT FROM
                            (r.change_details->'enrolment'->'before' = 'null'::jsonb))
                        OR (r.change_details->'enrolment'->'before' = 'null'::jsonb AND e.id IS NOT NULL)
                        OR (r.change_details->'enrolment'->'before' <> 'null'::jsonb AND (
                            e.id IS NULL
                            OR e.role IS DISTINCT FROM r.change_details->'enrolment'->'before'->>'role'
                            OR e.status IS DISTINCT FROM r.change_details->'enrolment'->'before'->>'status'
                            OR e.starts_at IS DISTINCT FROM
                                (r.change_details->'enrolment'->'before'->>'starts_at')::timestamptz
                            OR e.ends_at IS DISTINCT FROM
                                (r.change_details->'enrolment'->'before'->>'ends_at')::timestamptz
                            OR e.source_updated_at IS DISTINCT FROM
                                (r.change_details->'enrolment'->'before'->>'source_updated_at')::timestamptz
                        ))
                        OR (p.id IS NULL AND NOT jsonb_exists(r.change_details, 'person'))
                        OR (jsonb_exists(r.change_details, 'person') AND (
                            jsonb_typeof(r.change_details->'person') IS DISTINCT FROM 'object'
                            OR r.change_details->'person'->'before' IS NULL
                            OR jsonb_typeof(r.change_details->'person'->'after') IS DISTINCT FROM 'object'
                            OR r.change_details->'person'->>'owner_line' IS NULL
                            OR (r.change_details->'person'->'before' = 'null'::jsonb AND p.id IS NOT NULL)
                            OR (r.change_details->'person'->'before' <> 'null'::jsonb AND (
                                p.id IS NULL
                                OR p.first_name IS DISTINCT FROM r.change_details->'person'->'before'->>'first_name'
                                OR p.last_name IS DISTINCT FROM r.change_details->'person'->'before'->>'last_name'
                                OR p.source_updated_at IS DISTINCT FROM
                                    (r.change_details->'person'->'before'->>'source_updated_at')::timestamptz
                            ))
                            OR ((r.change_details->'person'->>'owner_line')::bigint = r.line_number AND (
                                r.first_name IS DISTINCT FROM r.change_details->'person'->'after'->>'first_name'
                                OR r.last_name IS DISTINCT FROM r.change_details->'person'->'after'->>'last_name'
                                OR r.source_updated_at IS DISTINCT FROM
                                    (r.change_details->'person'->'after'->>'source_updated_at')::timestamptz
                            ))
                        ))
                    )
                )
             ) LIMIT 1"
        );
        $statement->execute([$jobId]);
        return $statement->fetchColumn() === false;
    }

    public function write(int $jobId): bool
    {
        $expectedPeople = $this->count(
            "SELECT COUNT(*) FROM import_rows r WHERE r.import_job_id = ?
             AND r.action IN ('create', 'update', 'unchanged') AND jsonb_exists(r.change_details, 'person')
             AND (r.change_details->'person'->>'owner_line')::bigint = r.line_number",
            $jobId,
        );
        $people = $this->execute(
            "INSERT INTO people (email, first_name, last_name, source_updated_at)
             SELECT r.email, r.change_details->'person'->'after'->>'first_name',
                r.change_details->'person'->'after'->>'last_name',
                (r.change_details->'person'->'after'->>'source_updated_at')::timestamptz
             FROM import_rows r WHERE r.import_job_id = ? AND r.action IN ('create', 'update', 'unchanged')
                AND jsonb_exists(r.change_details, 'person')
                AND (r.change_details->'person'->>'owner_line')::bigint = r.line_number
             ON CONFLICT (email) DO UPDATE SET first_name = EXCLUDED.first_name, last_name = EXCLUDED.last_name,
                source_updated_at = EXCLUDED.source_updated_at, updated_at = NOW()
             WHERE people.source_updated_at < EXCLUDED.source_updated_at",
            $jobId,
        );
        if ($people !== $expectedPeople) {
            throw new RuntimeException('Person data changed after the preview.');
        }

        $courses = $this->execute(
            "INSERT INTO courses (course_code)
             SELECT DISTINCT course_code FROM import_rows WHERE import_job_id = ? AND action = 'create'
             ON CONFLICT (course_code) DO NOTHING",
            $jobId,
        );

        $predicate = "r.import_job_id = ? AND r.action IN ('create', 'update') AND (
            r.change_details->'enrolment'->'before' = 'null'::jsonb OR r.source_updated_at >
                (r.change_details->'enrolment'->'before'->>'source_updated_at')::timestamptz)";
        $expectedEnrolments = $this->count('SELECT COUNT(*) FROM import_rows r WHERE ' . $predicate, $jobId);
        $enrolments = $this->execute(
            "INSERT INTO enrolments (person_id, course_id, role, status, starts_at, ends_at, source_updated_at)
             SELECT p.id, c.id, r.role, r.status, r.starts_at, r.ends_at, r.source_updated_at
             FROM import_rows r JOIN people p ON p.email = r.email JOIN courses c ON c.course_code = r.course_code
             WHERE " . $predicate . "
             ON CONFLICT (person_id, course_id) DO UPDATE SET role = EXCLUDED.role, status = EXCLUDED.status,
                starts_at = EXCLUDED.starts_at, ends_at = EXCLUDED.ends_at,
                source_updated_at = EXCLUDED.source_updated_at, updated_at = NOW()
             WHERE enrolments.source_updated_at < EXCLUDED.source_updated_at",
            $jobId,
        );
        if ($enrolments !== $expectedEnrolments) {
            throw new RuntimeException('Enrolment data changed after the preview.');
        }
        return $people + $courses + $enrolments > 0;
    }

    private function count(string $sql, int $jobId): int
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute([$jobId]);
        return (int) $statement->fetchColumn();
    }

    private function execute(string $sql, int $jobId): int
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute([$jobId]);
        return $statement->rowCount();
    }
}
