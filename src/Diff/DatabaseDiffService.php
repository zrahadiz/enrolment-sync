<?php

declare(strict_types=1);

namespace App\Diff;

use App\Database\EnrolmentSnapshotReader;
use App\Domain\NormalisedEnrolment;
use App\Staging\RowStagingStore;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

final readonly class DatabaseDiffService
{
    private const LOOKUP_BATCH_ROWS = 10;
    private const LOOKUP_BATCH_BYTES = 262144;
    private const WRITE_BATCH_ROWS = 200;
    private const WRITE_BATCH_BYTES = 2097152;

    public function __construct(
        private EnrolmentDiffCalculator $calculator = new EnrolmentDiffCalculator(),
        private DiffResultAssembler $assembler = new DiffResultAssembler(),
    ) {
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
            if (
                $batch !== []
                && (count($batch) >= self::LOOKUP_BATCH_ROWS || $bytes + $size > self::LOOKUP_BATCH_BYTES)
            ) {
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
            $update = $this->assembler->assemble($row);
            $size = strlen(json_encode($update['details'], JSON_THROW_ON_ERROR));
            if ($updates !== [] && $bytes + $size > self::WRITE_BATCH_BYTES) {
                $store->writeDiffs($updates);
                $updates = [];
                $bytes = 0;
            }
            $updates[] = $update;
            $bytes += $size;
            if (count($updates) === self::WRITE_BATCH_ROWS) {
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
}
