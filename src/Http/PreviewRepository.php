<?php

declare(strict_types=1);

namespace App\Http;

use App\Staging\RawRowCodec;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use PDO;
use RuntimeException;

final readonly class PreviewRepository
{
    public function __construct(private PDO $connection)
    {
    }

    /** @return array<string, mixed>|null */
    public function summary(int $jobId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT id, filename, status, base_revision, created_at, applied_at FROM import_jobs WHERE id = ?'
        );
        $statement->execute([$jobId]);
        $job = $statement->fetch(PDO::FETCH_ASSOC);
        if ($job === false) {
            return null;
        }
        $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'conflict' => 0];
        $statement = $this->connection->prepare(
            'SELECT action, COUNT(*) AS count FROM import_rows WHERE import_job_id = ? GROUP BY action'
        );
        $statement->execute([$jobId]);
        $total = 0;
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $count = (int) $row['count'];
            $total += $count;
            if (is_string($row['action']) && array_key_exists($row['action'], $counts)) {
                $counts[$row['action']] = $count;
            }
        }
        $statement = $this->connection->prepare(
            'SELECT disposition, (SELECT COUNT(*) FROM import_snapshot_removals WHERE import_job_id = ?) AS total
             FROM import_snapshot_previews WHERE import_job_id = ?'
        );
        $statement->execute([$jobId, $jobId]);
        $snapshot = $statement->fetch(PDO::FETCH_ASSOC);
        return [
            'id' => (int) $job['id'],
            'filename' => $job['filename'],
            'status' => $job['status'],
            'base_revision' => $job['base_revision'] === null ? null : (int) $job['base_revision'],
            'created_at' => $this->date($job['created_at']),
            'applied_at' => $this->date($job['applied_at']),
            'total' => $total,
            'counts' => $counts,
            'snapshot_preview' => $snapshot === false ? null : [
                'status' => $snapshot['disposition'], 'total' => (int) $snapshot['total'],
            ],
        ];
    }

    public function exists(int $jobId): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM import_jobs WHERE id = ?');
        $statement->execute([$jobId]);
        return $statement->fetchColumn() !== false;
    }

    /** @return array<string, mixed> */
    public function removals(int $jobId, int $page, int $limit): array
    {
        $statement = $this->connection->prepare(
            'SELECT disposition FROM import_snapshot_previews WHERE import_job_id = ?'
        );
        $statement->execute([$jobId]);
        $disposition = $statement->fetchColumn();
        if ($disposition === false) {
            return ['status' => 'unavailable', 'page' => $page, 'limit' => $limit, 'total' => 0, 'rows' => []];
        }
        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM import_snapshot_removals WHERE import_job_id = ?'
        );
        $statement->execute([$jobId]);
        $total = (int) $statement->fetchColumn();
        $statement = $this->connection->prepare(
            'SELECT enrolment_id, email, first_name, last_name, course_code, role, status
             FROM import_snapshot_removals WHERE import_job_id = ? ORDER BY enrolment_id LIMIT ? OFFSET ?'
        );
        $statement->bindValue(1, $jobId, PDO::PARAM_INT);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->bindValue(3, ($page - 1) * $limit, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return ['status' => $disposition, 'page' => $page, 'limit' => $limit, 'total' => $total, 'rows' => $rows];
    }

    public function countRows(int $jobId, ?string $action, ?string $group = null): int
    {
        $sql = 'SELECT COUNT(*) FROM import_rows WHERE import_job_id = ?';
        $parameters = [$jobId];
        if ($action !== null) {
            $sql .= ' AND action = ?';
            $parameters[] = $action;
        }
        $sql .= $this->groupCondition($group);
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return (int) $statement->fetchColumn();
    }

    /** @return Generator<int, array<string, mixed>> */
    public function rows(int $jobId, ?string $action, int $page, int $limit, ?string $group = null): Generator
    {
        $offset = ($page - 1) * $limit;
        $lastLine = 0;
        $remaining = $limit;
        while ($remaining > 0) {
            $chunk = min(5, $remaining);
            $sql = 'SELECT line_number, action, reason, email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, validation_errors, change_details,
                CASE WHEN action IN (\'skip\', \'conflict\') THEN raw_data ELSE NULL END AS rejected_raw_data
                FROM import_rows WHERE import_job_id = ? AND line_number > ?';
            if ($action !== null) {
                $sql .= ' AND action = ?';
            }
            $sql .= $this->groupCondition($group);
            $sql .= ' ORDER BY line_number LIMIT ? OFFSET ?';
            $statement = $this->connection->prepare($sql);
            $index = 1;
            $statement->bindValue($index++, $jobId, PDO::PARAM_INT);
            $statement->bindValue($index++, $lastLine, PDO::PARAM_INT);
            if ($action !== null) {
                $statement->bindValue($index++, $action, PDO::PARAM_STR);
            }
            $statement->bindValue($index++, $chunk, PDO::PARAM_INT);
            $statement->bindValue($index, $offset, PDO::PARAM_INT);
            $statement->execute();
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $lastLine = (int) $row['line_number'];
                $count++;
                $remaining--;
                yield $this->formatRow($row);
            }
            $statement->closeCursor();
            if ($count < $chunk) {
                break;
            }
            $offset = 0;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        if (!is_string($row['validation_errors']) || !is_string($row['change_details'])) {
            throw new RuntimeException('Preview row contains invalid JSON.');
        }
        $errors = json_decode($row['validation_errors'], false, 512, JSON_THROW_ON_ERROR);
        $details = json_decode($row['change_details'], false, 512, JSON_THROW_ON_ERROR);
        if (!is_array($errors) || !is_object($details)) {
            throw new RuntimeException('Preview row contains invalid details.');
        }
        $result = [
            'line' => (int) $row['line_number'],
            'action' => $row['action'],
            'reason' => $row['reason'],
            'email' => $row['email'],
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'course_code' => $row['course_code'],
            'role' => $row['role'],
            'starts_at' => $this->date($row['starts_at']),
            'ends_at' => $this->date($row['ends_at']),
            'status' => $row['status'],
            'source_updated_at' => $this->date($row['source_updated_at']),
            'validation_errors' => $errors,
            'change_details' => $details,
        ];
        if (is_string($row['rejected_raw_data'])) {
            $raw = (new RawRowCodec())->decode((int) $row['line_number'], $row['rejected_raw_data']);
            $result['raw_fields'] = [];
            foreach (['email', 'first_name', 'last_name', 'course_code', 'role'] as $field) {
                $value = $raw->value($field);
                if ($value !== null && (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0"))) {
                    $value = 'base64:' . base64_encode($value);
                }
                $result['raw_fields'][$field] = $value;
            }
        }
        return $result;
    }

    private function groupCondition(?string $group): string
    {
        return match ($group) {
            'accepted' => " AND action IN ('create', 'update', 'unchanged')",
            'rejected' => " AND action IN ('skip', 'conflict')",
            null => '',
            default => throw new RuntimeException('Invalid preview group.'),
        };
    }

    private function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new RuntimeException('Preview contains an invalid timestamp.');
        }
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }
}
