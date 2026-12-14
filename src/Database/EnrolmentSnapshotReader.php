<?php

declare(strict_types=1);

namespace App\Database;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final readonly class EnrolmentSnapshotReader
{
    private const MAX_IDENTITIES = 100;
    private const MAX_BATCH_BYTES = 262144;
    private string $snapshot;

    public function __construct(private PDO $connection)
    {
        $this->requireSnapshot();
        $this->snapshot = $this->currentSnapshot();
    }

    /**
     * The caller must batch identities: at most 100, and at most 256 KiB of identity
     * bytes unless the batch contains a single larger identity.
     *
     * @param list<array{email: string, course_code: string}> $identities
     * @return list<array<string, mixed>>
     */
    public function find(array $identities): array
    {
        $this->requireSnapshot();
        if ($this->currentSnapshot() !== $this->snapshot) {
            throw new RuntimeException('Snapshot changed during the lookup.');
        }
        if ($identities === []) {
            return [];
        }
        if (count($identities) > self::MAX_IDENTITIES) {
            throw new InvalidArgumentException('Too many identities in a snapshot lookup.');
        }

        $bytes = 0;
        $parameters = [];
        foreach ($identities as $index => $identity) {
            $bytes += strlen($identity['email']) + strlen($identity['course_code']);
            $parameters[] = $index;
            $parameters[] = $identity['email'];
            $parameters[] = $identity['course_code'];
        }
        if (count($identities) > 1 && $bytes > self::MAX_BATCH_BYTES) {
            throw new InvalidArgumentException('Snapshot lookup batch exceeds the byte limit.');
        }

        $placeholders = '(CAST(? AS integer), CAST(? AS text), CAST(? AS text))';
        $values = implode(', ', array_fill(0, count($identities), $placeholders));
        $statement = $this->connection->prepare(
            'SELECT request.position, person.id AS person_id, person.first_name, person.last_name,
                person.source_updated_at AS person_updated_at, enrolment.id AS enrolment_id,
                enrolment.role, enrolment.status, enrolment.starts_at, enrolment.ends_at,
                enrolment.source_updated_at AS enrolment_updated_at
             FROM (VALUES ' . $values . ') AS request (position, email, course_code)
             LEFT JOIN people AS person ON person.email = request.email
             LEFT JOIN courses AS course ON course.course_code = request.course_code
             LEFT JOIN enrolments AS enrolment ON enrolment.person_id = person.id AND enrolment.course_id = course.id
             ORDER BY request.position'
        );
        if ($statement === false) {
            throw new RuntimeException('Could not prepare snapshot lookup.');
        }
        $statement->execute($parameters);

        /** @var list<array<string, mixed>> $results */
        $results = $statement->fetchAll(PDO::FETCH_ASSOC);
        return $results;
    }

    public function requireReadOnly(): void
    {
        $this->requireSnapshot();
        $statement = $this->connection->query('SHOW transaction_read_only');
        if ($statement === false || $statement->fetchColumn() !== 'on') {
            throw new InvalidArgumentException('A dry-run snapshot must use a read-only PostgreSQL transaction.');
        }
    }

    public function usesConnection(PDO $connection): bool
    {
        return $this->connection === $connection;
    }

    public function revision(): int
    {
        $this->requireSnapshot();
        if ($this->currentSnapshot() !== $this->snapshot) {
            throw new RuntimeException('Snapshot changed during the lookup.');
        }
        $statement = $this->connection->query('SELECT revision FROM sync_state WHERE id = 1');
        $revision = $statement === false ? false : $statement->fetchColumn();
        if (!is_int($revision) && !(is_string($revision) && ctype_digit($revision))) {
            throw new RuntimeException('Could not read the synchronisation revision.');
        }
        return (int) $revision;
    }

    private function requireSnapshot(): void
    {
        if ($this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || !$this->connection->inTransaction()) {
            throw new InvalidArgumentException('Snapshot lookup requires an active PostgreSQL transaction.');
        }

        $statement = $this->connection->query('SHOW transaction_isolation');
        if ($statement === false || !in_array($statement->fetchColumn(), ['repeatable read', 'serializable'], true)) {
            throw new InvalidArgumentException('Snapshot lookup requires repeatable read or serializable isolation.');
        }
    }

    private function currentSnapshot(): string
    {
        $statement = $this->connection->query('SELECT pg_current_snapshot()::text');
        $snapshot = $statement === false ? false : $statement->fetchColumn();
        if (!is_string($snapshot)) {
            throw new RuntimeException('Could not read the database snapshot.');
        }
        return $snapshot;
    }
}
