<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Apply\ApplyService;
use App\Apply\ApplyStatus;
use App\Apply\ImportNotApplicableException;
use App\Csv\CsvHeader;
use App\Csv\CsvReader;
use App\Csv\CsvRow;
use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\EnrolmentSnapshotReader;
use App\Database\SchemaManager;
use App\Diff\DatabaseDiffService;
use App\Import\SnapshotPreviewBuilder;
use App\Staging\ImportJobRepository;
use App\Staging\RowStagingStore;
use App\Validation\RowValidator;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class ApplyServiceTest extends TestCase
{
    private PDO $connection;
    private string $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->testConnection();
        $this->schema = 'apply_test_' . bin2hex(random_bytes(8));
        $this->connection->exec('CREATE SCHEMA ' . $this->schema);
        try {
            $this->connection->exec('SET search_path TO ' . $this->schema);
            (new SchemaManager($this->connection, dirname(__DIR__, 2) . '/database/schema.sql'))->createSchema();
        } catch (Throwable $exception) {
            $this->connection->exec('DROP SCHEMA ' . $this->schema . ' CASCADE');
            throw $exception;
        }
    }

    protected function tearDown(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->rollBack();
        }
        $this->connection->exec('DROP SCHEMA ' . $this->schema . ' CASCADE');
        parent::tearDown();
    }

    public function testApplyAndRepeatImportAreIdempotent(): void
    {
        $rows = [
            $this->row(1, 'same@example.com', 'A', 'First', 'student', '2026-01-01T13:00:00'),
            $this->row(2, 'same@example.com', 'B', 'Newest', 'student', '2026-01-02T13:00:00'),
            $this->row(3, 'invalid', 'C', 'Bad', 'student', '2026-01-02T13:00:00'),
        ];
        $job = $this->preview($this->connection, $rows);
        $service = new ApplyService($this->connection);
        $result = $service->apply($job);
        self::assertSame(ApplyStatus::Applied, $result->status);
        self::assertTrue($result->domainChanged);
        self::assertSame(1, $result->revision);
        self::assertSame(1, $this->tableCount('people'));
        self::assertSame(2, $this->tableCount('courses'));
        self::assertSame(2, $this->tableCount('enrolments'));
        self::assertSame('Newest', $this->connection->query('SELECT first_name FROM people')->fetchColumn());

        $again = $service->apply($job);
        self::assertSame(ApplyStatus::AlreadyApplied, $again->status);
        self::assertFalse($again->domainChanged);
        self::assertSame(1, $again->revision);

        $repeatJob = $this->preview($this->connection, $rows);
        $repeat = $service->apply($repeatJob);
        self::assertSame(ApplyStatus::Applied, $repeat->status);
        self::assertFalse($repeat->domainChanged);
        self::assertSame(1, $repeat->revision);
        self::assertSame(2, $this->tableCount('enrolments'));
    }

    public function testCleanSnapshotRemovesOnlyPreviewedEnrolmentsAndIsIdempotent(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $second = $this->row(2, 'second@example.test', 'B', 'Second', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$first, $second]));
        $job = $this->preview($this->connection, [$first]);
        self::assertSame(2, $this->tableCount('enrolments'));
        $result = $service->apply($job);
        self::assertSame(1, $result->removed);
        self::assertTrue($result->domainChanged);
        self::assertSame(2, $result->revision);
        self::assertSame(1, $this->tableCount('enrolments'));
        self::assertSame(ApplyStatus::AlreadyApplied, $service->apply($job)->status);
        $again = $service->apply($this->preview($this->connection, [$first]));
        self::assertFalse($again->domainChanged);
        self::assertSame(2, $again->revision);
    }

    public function testRejectedAndStaleRowsWithholdRemovals(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-02T13:00:00');
        $second = $this->row(2, 'second@example.test', 'B', 'Second', 'student', '2026-01-02T13:00:00');
        $service->apply($this->preview($this->connection, [$first, $second]));
        $invalid = $this->row(2, 'invalid', 'C', 'Bad', 'student', '2026-01-02T13:00:00');
        $result = $service->apply($this->preview($this->connection, [$first, $invalid]));
        self::assertSame(0, $result->removed);
        self::assertSame(2, $this->tableCount('enrolments'));
        $stale = $this->row(1, 'first@example.test', 'A', 'Old', 'student', '2026-01-01T13:00:00');
        $result = $service->apply($this->preview($this->connection, [$stale]));
        self::assertSame(0, $result->removed);
        self::assertSame(2, $this->tableCount('enrolments'));
        $conflict = $this->row(2, 'first@example.test', 'A', 'First', 'teacher', '2026-01-02T13:00:00');
        $result = $service->apply($this->preview($this->connection, [$first, $conflict]));
        self::assertSame(0, $result->removed);
        self::assertSame(2, $this->tableCount('enrolments'));
    }

    public function testHeaderOnlySnapshotRequiresExplicitConfirmation(): void
    {
        $service = new ApplyService($this->connection);
        $row = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$row]));
        $job = $this->preview($this->connection, []);
        try {
            $service->apply($job);
            self::fail('An empty snapshot must require confirmation.');
        } catch (ImportNotApplicableException $exception) {
            self::assertStringContainsString('empty snapshot', $exception->getMessage());
        }
        self::assertSame(1, $this->tableCount('enrolments'));
        self::assertSame(1, $service->apply($job, true)->removed);
        self::assertSame(0, $this->tableCount('enrolments'));
    }

    public function testChangedRemovalCandidateMakesPreviewOutdated(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $second = $this->row(2, 'second@example.test', 'B', 'Second', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$first, $second]));
        $job = $this->preview($this->connection, [$first]);
        $this->connection->exec("UPDATE enrolments SET role = 'teacher' WHERE id =
            (SELECT enrolment_id FROM import_snapshot_removals WHERE import_job_id = " . $job . ')');
        self::assertSame(ApplyStatus::Outdated, $service->apply($job)->status);
        self::assertSame(2, $this->tableCount('enrolments'));
    }

    public function testLegacyPreviewWithoutSnapshotDataCannotBeApplied(): void
    {
        $row = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $job = $this->preview($this->connection, [$row]);
        $statement = $this->connection->prepare('DELETE FROM import_snapshot_previews WHERE import_job_id = ?');
        $statement->execute([$job]);
        self::assertSame(ApplyStatus::Outdated, (new ApplyService($this->connection))->apply($job)->status);
        self::assertSame(0, $this->tableCount('enrolments'));
    }

    public function testLegacyRemovalWithoutTimestampDetailsRequiresFreshPreview(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $second = $this->row(2, 'second@example.test', 'B', 'Second', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$first, $second]));
        $job = $this->preview($this->connection, [$first]);
        $statement = $this->connection->prepare(
            'UPDATE import_snapshot_removals SET starts_at = NULL WHERE import_job_id = ?'
        );
        $statement->execute([$job]);
        self::assertSame(ApplyStatus::Outdated, $service->apply($job)->status);
        self::assertSame(2, $this->tableCount('enrolments'));
    }

    public function testDeleteFailureRollsBackUpdatesAndRevision(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $second = $this->row(2, 'second@example.test', 'B', 'Second', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$first, $second]));
        $changed = $this->row(1, 'first@example.test', 'A', 'First', 'teacher', '2026-01-02T13:00:00');
        $job = $this->preview($this->connection, [$changed]);
        $this->connection->exec(
            "CREATE FUNCTION fail_delete() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN RAISE EXCEPTION 'injected delete failure'; END \$\$"
        );
        $this->connection->exec(
            'CREATE TRIGGER fail_delete BEFORE DELETE ON enrolments FOR EACH ROW EXECUTE FUNCTION fail_delete()'
        );
        try {
            $service->apply($job);
            self::fail('An injected delete failure must roll back the transaction.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('injected delete failure', $exception->getMessage());
        }
        self::assertSame(2, $this->tableCount('enrolments'));
        self::assertSame(1, (int) $this->connection->query('SELECT revision FROM sync_state')->fetchColumn());
        self::assertSame('student', $this->connection->query("SELECT role FROM enrolments e
            JOIN courses c ON c.id = e.course_id WHERE c.course_code = 'A'")->fetchColumn());
    }

    public function testNewerUpdatesAndOlderOrEqualDifferencesAreSkipped(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'person@example.com', 'A', 'First', 'student', '2026-01-02T13:00:00');
        $service->apply($this->preview($this->connection, [$first]));

        $older = $this->row(1, 'person@example.com', 'A', 'Old', 'teacher', '2026-01-01T13:00:00');
        $equal = $this->row(2, 'person@example.com', 'B', 'Equal', 'student', '2026-01-02T13:00:00');
        $olderResult = $service->apply($this->preview($this->connection, [$older]));
        self::assertFalse($olderResult->domainChanged);
        self::assertSame(1, $olderResult->revision);
        $newer = $this->row(1, 'person@example.com', 'A', 'New', 'teacher', '2026-01-03T13:00:00');
        $newerResult = $service->apply($this->preview($this->connection, [$newer, $equal]));
        self::assertTrue($newerResult->domainChanged);
        self::assertSame(2, $newerResult->revision);
        $statement = $this->connection->query(
            "SELECT role FROM enrolments e JOIN courses c ON c.id = e.course_id WHERE c.course_code = 'A'"
        );
        self::assertSame('teacher', $statement->fetchColumn());
        self::assertSame('New', $this->connection->query('SELECT first_name FROM people')->fetchColumn());

        $equalDifferent = $this->row(1, 'person@example.com', 'A', 'Ignored', 'student', '2026-01-03T13:00:00');
        $sameResult = $service->apply($this->preview($this->connection, [$equalDifferent]));
        self::assertFalse($sameResult->domainChanged);
        self::assertSame(2, $sameResult->revision);
    }

    public function testOlderPreviewIsMarkedOutdated(): void
    {
        $secondConnection = $this->testConnection();
        $secondConnection->exec('SET search_path TO ' . $this->schema);
        $first = $this->preview($this->connection, [
            $this->row(1, 'first@example.com', 'A', 'First', 'student', '2026-01-01T13:00:00'),
        ]);
        $second = $this->preview($secondConnection, [
            $this->row(1, 'second@example.com', 'B', 'Second', 'student', '2026-01-01T13:00:00'),
        ]);
        (new ApplyService($this->connection))->apply($first);
        $result = (new ApplyService($secondConnection))->apply($second);
        self::assertSame(ApplyStatus::Outdated, $result->status);
        self::assertFalse($result->domainChanged);
        self::assertSame(1, $this->tableCount('people'));
        $statement = $this->connection->prepare('SELECT status FROM import_jobs WHERE id = ?');
        $statement->execute([$second]);
        self::assertSame('outdated', $statement->fetchColumn());
        self::assertSame(ApplyStatus::Outdated, (new ApplyService($secondConnection))->apply($second)->status);
    }

    public function testChangedStoredValuesAlsoInvalidatePreview(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'person@example.com', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$first]));
        $newer = $this->row(1, 'person@example.com', 'A', 'New', 'teacher', '2026-01-02T13:00:00');
        $job = $this->preview($this->connection, [$newer]);
        $this->connection->exec("UPDATE people SET first_name = 'External' WHERE email = 'person@example.com'");

        $result = $service->apply($job);
        self::assertSame(ApplyStatus::Outdated, $result->status);
        self::assertFalse($result->domainChanged);
        self::assertSame('External', $this->connection->query('SELECT first_name FROM people')->fetchColumn());
        self::assertSame('student', $this->connection->query('SELECT role FROM enrolments')->fetchColumn());
    }

    public function testPersonOnlyChangeAdvancesRevisionWithoutRewritingEnrolment(): void
    {
        $this->connection->exec(
            "INSERT INTO people (email, first_name, last_name, source_updated_at)
             VALUES ('person@example.com', 'Old', 'Person', '2026-01-01T00:00:00Z')"
        );
        $this->connection->exec("INSERT INTO courses (course_code) VALUES ('A')");
        $this->connection->exec(
            "INSERT INTO enrolments (person_id, course_id, role, status, starts_at, ends_at, source_updated_at)
             SELECT p.id, c.id, 'student', 'active', '2026-02-01T00:00:00Z', '2026-11-01T00:00:00Z',
                '2026-01-03T00:00:00Z' FROM people p CROSS JOIN courses c"
        );
        $row = $this->row(1, 'person@example.com', 'A', 'New', 'student', '2026-01-03T13:00:00');
        $job = $this->preview($this->connection, [$row]);
        $before = $this->connection->query('SELECT updated_at FROM enrolments')->fetchColumn();
        $result = (new ApplyService($this->connection))->apply($job);
        self::assertTrue($result->domainChanged);
        self::assertSame(1, $result->revision);
        self::assertSame('New', $this->connection->query('SELECT first_name FROM people')->fetchColumn());
        self::assertSame($before, $this->connection->query('SELECT updated_at FROM enrolments')->fetchColumn());
    }

    public function testNewerUnchangedValuesAdvanceBothWatermarks(): void
    {
        $service = new ApplyService($this->connection);
        $first = $this->row(1, 'person@example.com', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$first]));
        $newer = $this->row(1, 'person@example.com', 'A', 'First', 'student', '2026-01-02T13:00:00');
        $result = $service->apply($this->preview($this->connection, [$newer]));

        self::assertTrue($result->domainChanged);
        self::assertSame(2, $result->revision);
        self::assertSame(
            '2026-01-02 00:00:00+00',
            $this->connection->query('SELECT source_updated_at FROM people')->fetchColumn(),
        );
        self::assertSame(
            '2026-01-02 00:00:00+00',
            $this->connection->query('SELECT source_updated_at FROM enrolments')->fetchColumn(),
        );
    }

    public function testSampleAppliesOnlyValidNonConflictingRows(): void
    {
        $rows = iterator_to_array(
            (new CsvReader())->read(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv'),
            false,
        );
        $job = $this->preview($this->connection, $rows);
        $result = (new ApplyService($this->connection))->apply($job);
        self::assertSame(ApplyStatus::Applied, $result->status);
        self::assertSame(32, $this->tableCount('enrolments'));
        $statement = $this->connection->prepare(
            "SELECT COUNT(*) FROM import_rows WHERE import_job_id = ? AND action = 'skip'"
        );
        $statement->execute([$job]);
        self::assertSame(2, (int) $statement->fetchColumn());
        $statement = $this->connection->prepare(
            "SELECT COUNT(*) FROM import_rows WHERE import_job_id = ? AND action = 'conflict'"
        );
        $statement->execute([$job]);
        self::assertSame(2, (int) $statement->fetchColumn());
    }

    public function testFailureRollsBackDomainWritesJobAndRevision(): void
    {
        $job = $this->preview($this->connection, [
            $this->row(1, 'failure@example.com', 'A', 'Test', 'student', '2026-01-01T13:00:00'),
        ]);
        $this->connection->exec(
            "CREATE FUNCTION fail_apply() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN RAISE EXCEPTION 'injected apply failure'; END \$\$"
        );
        $this->connection->exec(
            'CREATE TRIGGER fail_apply BEFORE INSERT ON enrolments FOR EACH ROW EXECUTE FUNCTION fail_apply()'
        );
        try {
            (new ApplyService($this->connection))->apply($job);
            self::fail('The injected failure should stop apply.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('injected apply failure', $exception->getMessage());
        }
        self::assertSame(0, $this->tableCount('people'));
        self::assertSame(0, $this->tableCount('courses'));
        self::assertSame(0, $this->tableCount('enrolments'));
        self::assertSame(0, (int) $this->connection->query('SELECT revision FROM sync_state')->fetchColumn());
        $statement = $this->connection->prepare('SELECT status FROM import_jobs WHERE id = ?');
        $statement->execute([$job]);
        self::assertSame('previewed', $statement->fetchColumn());
    }

    public function testRevisionRowSerialisesConcurrentApplyAttempts(): void
    {
        $job = $this->preview($this->connection, [
            $this->row(1, 'locked@example.com', 'A', 'Test', 'student', '2026-01-01T13:00:00'),
        ]);
        $other = $this->testConnection();
        $other->exec('SET search_path TO ' . $this->schema);
        $other->exec("SET lock_timeout = '250ms'");
        $this->connection->beginTransaction();
        try {
            $this->connection->query('SELECT revision FROM sync_state WHERE id = 1 FOR UPDATE');
            try {
                (new ApplyService($other))->apply($job);
                self::fail('The concurrent apply should wait for the revision lock.');
            } catch (PDOException $exception) {
                self::assertSame('55P03', (string) $exception->getCode());
                self::assertFalse($other->inTransaction());
            }
        } finally {
            $this->connection->rollBack();
        }
        self::assertSame(ApplyStatus::Applied, (new ApplyService($other))->apply($job)->status);
        self::assertSame(1, $this->tableCount('enrolments'));
    }

    public function testConcurrentAppliesSerializeAndSecondPreviewBecomesOutdated(): void
    {
        $first = $this->preview($this->connection, [
            $this->row(1, 'first@example.com', 'A', 'First', 'student', '2026-01-01T13:00:00'),
        ]);
        $second = $this->preview($this->connection, [
            $this->row(1, 'second@example.com', 'B', 'Second', 'student', '2026-01-01T13:00:00'),
        ]);
        $this->connection->exec(
            "CREATE FUNCTION slow_apply() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN PERFORM pg_sleep(2); RETURN NEW; END \$\$"
        );
        $this->connection->exec(
            'CREATE TRIGGER slow_apply BEFORE INSERT ON enrolments FOR EACH ROW EXECUTE FUNCTION slow_apply()'
        );
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/apply_worker.php', $this->schema, (string) $first],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            $statement = $this->connection->prepare(
                "SELECT COUNT(*) FROM pg_stat_activity WHERE application_name = ? AND wait_event = 'PgSleep'"
            );
            $deadline = microtime(true) + 10;
            $waiting = false;
            while (microtime(true) < $deadline) {
                $statement->execute([$this->schema]);
                if ((int) $statement->fetchColumn() === 1) {
                    $waiting = true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($waiting, 'The first apply did not reach the controlled overlap.');
            $secondResult = (new ApplyService($this->connection))->apply($second);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $process = null;
            self::assertSame(0, $exitCode, $error === false ? '' : $error);
            self::assertIsString($output);
            self::assertSame(['status' => 'applied', 'revision' => 1], json_decode($output, true));
            self::assertSame(ApplyStatus::Outdated, $secondResult->status);
            self::assertSame(1, $this->tableCount('enrolments'));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
        }
    }

    public function testConcurrentRemovalPreviewsCannotBothApply(): void
    {
        $service = new ApplyService($this->connection);
        $firstRow = $this->row(1, 'first@example.test', 'A', 'First', 'student', '2026-01-01T13:00:00');
        $secondRow = $this->row(2, 'second@example.test', 'B', 'Second', 'student', '2026-01-01T13:00:00');
        $service->apply($this->preview($this->connection, [$firstRow, $secondRow]));
        $first = $this->preview($this->connection, [$firstRow]);
        $second = $this->preview($this->connection, [$this->row(
            1,
            'second@example.test',
            'B',
            'Second',
            'student',
            '2026-01-01T13:00:00',
        )]);
        $this->connection->exec(
            "CREATE FUNCTION slow_delete() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN PERFORM pg_sleep(2); RETURN OLD; END \$\$"
        );
        $this->connection->exec(
            'CREATE TRIGGER slow_delete BEFORE DELETE ON enrolments FOR EACH ROW EXECUTE FUNCTION slow_delete()'
        );
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/apply_worker.php', $this->schema, (string) $first],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            $statement = $this->connection->prepare(
                "SELECT COUNT(*) FROM pg_stat_activity WHERE application_name = ? AND wait_event = 'PgSleep'"
            );
            $deadline = microtime(true) + 10;
            $waiting = false;
            while (microtime(true) < $deadline) {
                $statement->execute([$this->schema]);
                if ((int) $statement->fetchColumn() === 1) {
                    $waiting = true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($waiting, 'The first removal did not reach the controlled overlap.');
            $secondResult = $service->apply($second);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $process = null;
            self::assertSame(0, $exit, $error === false ? '' : $error);
            self::assertIsString($output);
            self::assertSame(['status' => 'applied', 'revision' => 2], json_decode($output, true));
            self::assertSame(ApplyStatus::Outdated, $secondResult->status);
            self::assertSame(1, $this->tableCount('enrolments'));
            self::assertSame('first@example.test', $this->connection->query(
                'SELECT p.email FROM enrolments e JOIN people p ON p.id = e.person_id'
            )->fetchColumn());
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
        }
    }

    /** @param list<CsvRow> $rows */
    private function preview(PDO $connection, array $rows): int
    {
        $connection->beginTransaction();
        try {
            $connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $job = (new ImportJobRepository($connection))->create('test.csv', str_repeat('a', 64));
            $store = RowStagingStore::persistent($connection, $job);
            try {
                $validator = new RowValidator();
                foreach ($rows as $row) {
                    $store->append($row, $validator->validate($row));
                }
                $store->classifyFileRows();
                (new DatabaseDiffService())->classify($store, new EnrolmentSnapshotReader($connection));
                (new SnapshotPreviewBuilder($connection))->build($job, $store);
            } finally {
                $store->close();
            }
            $connection->commit();
            return $job;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private function row(int $line, string $email, string $course, string $name, string $role, string $updated): CsvRow
    {
        $values = [
            'email' => $email, 'first_name' => $name, 'last_name' => 'Person', 'course_code' => $course,
            'role' => $role, 'starts_at' => '2026-02-01T13:00:00', 'ends_at' => '2026-11-01T13:00:00',
            'status' => 'active', 'source_updated_at' => $updated,
        ];
        return new CsvRow(new CsvHeader(array_keys($values)), $line, array_values($values));
    }

    private function tableCount(string $table): int
    {
        return (int) $this->connection->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    private function testConnection(): PDO
    {
        $values = [];
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $key) {
            $value = getenv('TEST_DB_' . $key);
            if ($value === false || $value === '') {
                throw new RuntimeException('Test database configuration is incomplete.');
            }
            $values[$key] = $value;
        }
        if ($values['NAME'] !== 'sync_test' || $values['USER'] !== 'sync_test') {
            throw new RuntimeException('Unsafe test database configuration.');
        }
        $connection = (new ConnectionFactory(new DatabaseConfig(
            $values['HOST'],
            (int) $values['PORT'],
            $values['NAME'],
            $values['USER'],
            $values['PASSWORD'],
        )))->create();
        $statement = $connection->query('SELECT current_database() AS database, current_user AS username');
        $identity = $statement === false ? false : $statement->fetch();
        if (!is_array($identity) || $identity['database'] !== 'sync_test' || $identity['username'] !== 'sync_test') {
            throw new RuntimeException('Unsafe test database connection.');
        }
        return $connection;
    }
}
