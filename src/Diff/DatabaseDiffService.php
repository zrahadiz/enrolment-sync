<?php

declare(strict_types=1);

namespace App\Diff;

use App\Database\EnrolmentSnapshotReader;
use App\Domain\NormalisedEnrolment;
use App\Staging\RowStagingStore;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final readonly class DatabaseDiffService
{
    public function __construct(private EnrolmentDiffCalculator $calculator = new EnrolmentDiffCalculator())
    {
    }

    public function classify(RowStagingStore $store, EnrolmentSnapshotReader $snapshot): void
    {
        $store->beginDiff($snapshot);
        try {
            $store->setBaseRevision($snapshot->revision());
            $workspace = new DiffWorkspace();
            try {
                $this->populateWorkspace($store, $snapshot, $workspace);
                $this->writeWorkspace($store, $workspace);
            } finally {
                $workspace->close();
            }
            $store->finishDiff();
        } catch (Throwable $exception) {
            $store->rollbackDiff();
            throw $exception;
        }
    }

    private function populateWorkspace(
        RowStagingStore $store,
        EnrolmentSnapshotReader $snapshot,
        DiffWorkspace $workspace,
    ): void {
        /** @var list<array{line: int, enrolment: NormalisedEnrolment}> $batch */
        $batch = [];
        $bytes = 0;
        foreach ($store->rows() as $row) {
            if ($row['action'] !== null) {
                continue;
            }
            $incoming = $this->enrolment($row);
            $size = strlen($incoming->email) + strlen($incoming->courseCode);
            if ($batch !== [] && (count($batch) >= 10 || $bytes + $size > 262144)) {
                $this->processBatch($workspace, $snapshot, $batch);
                $batch = [];
                $bytes = 0;
            }
            $batch[] = ['line' => (int) $row['line_number'], 'enrolment' => $incoming];
            $bytes += $size;
        }
        $this->processBatch($workspace, $snapshot, $batch);
        $workspace->finish();
    }

    private function writeWorkspace(RowStagingStore $store, DiffWorkspace $workspace): void
    {
        $updates = [];
        $bytes = 0;
        foreach ($workspace->rows() as $row) {
            $update = $this->finalise($row);
            $size = strlen(json_encode($update['details'], JSON_THROW_ON_ERROR));
            if ($updates !== [] && $bytes + $size > 2097152) {
                $store->writeDiffs($updates);
                $updates = [];
                $bytes = 0;
            }
            $updates[] = $update;
            $bytes += $size;
            if (count($updates) === 200) {
                $store->writeDiffs($updates);
                $updates = [];
                $bytes = 0;
            }
        }
        $store->writeDiffs($updates);
    }

    /**
     * @param list<array{line: int, enrolment: NormalisedEnrolment}> $batch
     */
    private function processBatch(DiffWorkspace $workspace, EnrolmentSnapshotReader $snapshot, array $batch): void
    {
        $identities = array_map(static fn ($item) => [
            'email' => $item['enrolment']->email,
            'course_code' => $item['enrolment']->courseCode,
        ], $batch);
        $matches = $snapshot->find($identities);
        if (count($matches) !== count($batch)) {
            throw new RuntimeException('Snapshot lookup returned an unexpected number of rows.');
        }
        foreach ($batch as $index => $item) {
            $decision = $this->calculator->calculate($item['enrolment'], $matches[$index]);
            $workspace->add($item['line'], $item['enrolment'], $decision, $matches[$index]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{line: int, action: string, reason: string, details: array<string, mixed>}
     */
    private function finalise(array $row): array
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

    /** @param array<string, mixed> $row */
    private function enrolment(array $row): NormalisedEnrolment
    {
        $fields = ['email', 'first_name', 'last_name', 'course_code', 'role',
            'starts_at', 'ends_at', 'status', 'source_updated_at'];
        foreach ($fields as $field) {
            if (!isset($row[$field]) || !is_string($row[$field])) {
                throw new RuntimeException('Staged enrolment contains invalid data.');
            }
        }
        return new NormalisedEnrolment(
            $row['email'],
            $row['first_name'],
            $row['last_name'],
            $row['course_code'],
            $row['role'],
            new DateTimeImmutable($row['starts_at']),
            new DateTimeImmutable($row['ends_at']),
            $row['status'],
            new DateTimeImmutable($row['source_updated_at']),
        );
    }

    private function utc(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }
}
