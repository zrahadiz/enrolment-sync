<?php

declare(strict_types=1);

namespace App\Diff;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Combines a row decision with the selected shared-person change. */
final readonly class DiffResultAssembler
{
    /**
     * @param array<string, mixed> $row
     * @return array{line: int, action: string, reason: string, details: array<string, mixed>}
     */
    public function assemble(array $row): array
    {
        if (!is_string($row['details']) || !is_string($row['action']) || !is_string($row['reason'])) {
            throw new RuntimeException('Diff workspace contains invalid data.');
        }
        $details = json_decode($row['details'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($details)) {
            throw new RuntimeException('Diff workspace contains invalid details.');
        }
        $action = $row['action'];
        if ($action !== 'skip' && $row['person_line'] !== null) {
            if (!is_string($row['before_json']) || !is_string($row['source_updated_at'])) {
                throw new RuntimeException('Diff workspace contains invalid person data.');
            }
            $before = json_decode($row['before_json'], true, 512, JSON_THROW_ON_ERROR);
            if ($before !== null && !is_array($before)) {
                throw new RuntimeException('Diff workspace contains invalid person data.');
            }
            $after = [
                'first_name' => $row['first_name'],
                'last_name' => $row['last_name'],
                'source_updated_at' => $row['source_updated_at'],
            ];
            if ($before !== null) {
                if (!isset($before['source_updated_at']) || !is_string($before['source_updated_at'])) {
                    throw new RuntimeException('Diff workspace contains invalid person timestamp.');
                }
                $before['source_updated_at'] = $this->utc($before['source_updated_at']);
            }
            if ($before === null || $after['source_updated_at'] > $before['source_updated_at']) {
                $details['person'] = [
                    'before' => $before,
                    'after' => $after,
                    'owner_line' => (int) $row['person_line'],
                    'affects_all_enrolments' => true,
                ];
                if ($action === 'unchanged') {
                    $action = 'update';
                }
            }
        }

        return ['line' => (int) $row['line'], 'action' => $action, 'reason' => $row['reason'], 'details' => $details];
    }

    private function utc(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }
}
