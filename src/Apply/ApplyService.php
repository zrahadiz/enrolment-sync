<?php

declare(strict_types=1);

namespace App\Apply;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final readonly class ApplyService
{
    public function __construct(private PDO $connection)
    {
    }

    public function apply(int $jobId, bool $confirmEmptySnapshot = false): ApplyResult
    {
        if ($jobId < 1 || $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new InvalidArgumentException('Apply requires PostgreSQL and a positive import job ID.');
        }
        if ($this->connection->inTransaction()) {
            throw new RuntimeException('Apply requires a connection without an active transaction.');
        }

        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->query('SELECT revision FROM sync_state WHERE id = 1 FOR UPDATE');
            $revision = $statement === false ? false : $statement->fetchColumn();
            if ($revision === false) {
                throw new RuntimeException('Synchronisation state is missing.');
            }
            $revision = (int) $revision;

            $statement = $this->connection->prepare(
                'SELECT status, base_revision FROM import_jobs WHERE id = ? FOR UPDATE'
            );
            $statement->execute([$jobId]);
            $job = $statement->fetch(PDO::FETCH_ASSOC);
            if ($job === false) {
                throw new ImportJobNotFoundException('Import job was not found.');
            }
            if ($job['status'] === 'applied') {
                $this->connection->commit();
                return new ApplyResult(ApplyStatus::AlreadyApplied, $revision, false);
            }
            if ($job['status'] === 'outdated') {
                $this->connection->commit();
                return new ApplyResult(ApplyStatus::Outdated, $revision, false);
            }
            if ($job['status'] !== 'previewed' || $job['base_revision'] === null) {
                throw new ImportNotApplicableException('Import job does not have an applicable preview.');
            }
            // Previews made by the former conflict-selection workflow must be rebuilt.
            $statement = $this->connection->prepare(
                'SELECT EXISTS (SELECT 1 FROM import_conflict_resolutions WHERE import_job_id = ?)'
            );
            $statement->execute([$jobId]);
            $hasLegacySelections = (bool) $statement->fetchColumn();

            $writer = new ApplyWriter($this->connection);
            $removals = new SnapshotRemovalWriter($this->connection);
            $disposition = $removals->disposition($jobId);
            if (
                $hasLegacySelections || $disposition === null || (int) $job['base_revision'] !== $revision
                || !$writer->matchesPreview($jobId)
                || ($disposition !== 'withheld' && !$removals->matchesPreview($jobId))
            ) {
                $statement = $this->connection->prepare("UPDATE import_jobs SET status = 'outdated' WHERE id = ?");
                $statement->execute([$jobId]);
                $this->connection->commit();
                return new ApplyResult(ApplyStatus::Outdated, $revision, false);
            }

            if ($disposition === 'empty' && !$confirmEmptySnapshot) {
                throw new ImportNotApplicableException('Confirm the empty snapshot before applying.');
            }

            $statement = $this->connection->prepare("UPDATE import_jobs SET status = 'applying' WHERE id = ?");
            $statement->execute([$jobId]);
            $changed = $writer->write($jobId);
            $removed = $disposition === 'withheld' ? 0 : $removals->remove($jobId);
            $changed = $changed || $removed > 0;
            if ($changed) {
                $statement = $this->connection->query(
                    'UPDATE sync_state SET revision = revision + 1, updated_at = NOW() WHERE id = 1 RETURNING revision'
                );
                if ($statement === false || ($newRevision = $statement->fetchColumn()) === false) {
                    throw new RuntimeException('Could not advance the synchronisation revision.');
                }
                $revision = (int) $newRevision;
            }
            $statement = $this->connection->prepare(
                "UPDATE import_jobs SET status = 'applied', applied_at = NOW() WHERE id = ?"
            );
            $statement->execute([$jobId]);
            $this->connection->commit();
            return new ApplyResult(ApplyStatus::Applied, $revision, $changed, $removed);
        } catch (Throwable $exception) {
            $this->rollback();
            throw $exception;
        }
    }

    private function rollback(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->rollBack();
        }
    }
}
