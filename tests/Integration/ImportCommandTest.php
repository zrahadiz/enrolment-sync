<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class ImportCommandTest extends TestCase
{
    private PDO $connection;
    private string $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->testConnection();
        $this->schema = 'cli_test_' . bin2hex(random_bytes(8));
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

    public function testJsonDryRunLeavesDatabaseUnchanged(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $before = $this->state();
        [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $sample, '--dry-run', '--format=json']);

        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['rows'], array_keys($decoded));
        self::assertCount(36, $decoded['rows']);
        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $decoded['rows'][0]);
        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $decoded['rows'][4]);
        self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $decoded['rows'][9]);
        self::assertSame(
            ['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            $decoded['rows'][14],
        );
        self::assertSame($before, $this->state());
    }

    public function testApplyThenRepeatImportIsIdempotent(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $sample, '--format=json']);
        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        $first = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(32, array_filter($first['rows'], static fn ($row) => $row['action'] === 'create'));
        self::assertSame(32, $this->state()['enrolments']);
        self::assertSame(1, $this->state()['revision']);

        [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $sample, '--format=json']);
        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        $second = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(32, array_filter($second['rows'], static fn ($row) => $row['action'] === 'unchanged'));
        self::assertSame(32, $this->state()['enrolments']);
        self::assertSame(1, $this->state()['revision']);
    }

    public function testDryRunPreservesExistingDatabaseContents(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        [$exit, , $stderr] = $this->runCli(['import', '--file', $sample, '--format=json']);
        self::assertSame(0, $exit, $stderr);
        $before = $this->contentHashes();

        [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $sample, '--dry-run', '--format=json']);
        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(32, array_filter($result['rows'], static fn ($row) => $row['action'] === 'unchanged'));
        self::assertSame($before, $this->contentHashes());
    }

    public function testDryRunReportsUnmatchedCountWithoutChangingJsonOrDatabase(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cli_snapshot_');
        self::assertNotFalse($path);
        try {
            $header = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";
            $first = "first@example.test,First,Person,A,student,2026-01-01T12:00:00,"
                . "2026-12-01T12:00:00,active,2026-01-01T12:00:00\n";
            $second = "second@example.test,Second,Person,B,student,2026-01-01T12:00:00,"
                . "2026-12-01T12:00:00,active,2026-01-01T12:00:00\n";
            file_put_contents($path, $header . $first . $second);
            [$exit, , $stderr] = $this->runCli(['import', '--file', $path, '--format=json']);
            self::assertSame(0, $exit, $stderr);
            $before = $this->contentHashes();
            file_put_contents($path, $header . $first);
            [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $path, '--dry-run', '--format=json']);
            self::assertSame(0, $exit, $stderr);
            self::assertSame(['rows'], array_keys(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)));
            self::assertStringContainsString('Unmatched enrolments: 1', $stderr);
            self::assertStringContainsString('will be removed', $stderr);
            self::assertSame($before, $this->contentHashes());
            [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $path, '--format=json']);
            self::assertSame(0, $exit, $stderr);
            self::assertSame(['rows'], array_keys(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)));
            self::assertSame(1, $this->state()['enrolments']);
        } finally {
            unlink($path);
        }
    }

    public function testDryRunCountsManyExistingUnmatchedEnrolments(): void
    {
        $this->connection->exec(
            "INSERT INTO people (email, first_name, last_name, source_updated_at)
             SELECT 'person' || n || '@example.test', 'Synthetic', 'Person', '2026-01-01T00:00:00Z'
             FROM generate_series(1, 1000) AS n"
        );
        $this->connection->exec("INSERT INTO courses (course_code) VALUES ('OLD')");
        $this->connection->exec(
            "INSERT INTO enrolments (person_id, course_id, role, status, starts_at, ends_at, source_updated_at)
             SELECT p.id, c.id, 'student', 'active', '2026-02-01T00:00:00Z',
                '2026-11-01T00:00:00Z', '2026-01-01T00:00:00Z' FROM people p CROSS JOIN courses c"
        );
        $path = tempnam(sys_get_temp_dir(), 'cli_many_');
        self::assertNotFalse($path);
        try {
            file_put_contents($path, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,"
                . "source_updated_at\nnew@example.test,New,Person,NEW,student,2026-01-01T12:00:00,"
                . "2026-12-01T12:00:00,active,2026-01-01T12:00:00\n");
            $before = $this->contentHashes();
            [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $path, '--dry-run', '--format=json']);
            self::assertSame(0, $exit, $stderr);
            self::assertStringContainsString('Unmatched enrolments: 1000', $stderr);
            self::assertSame(['rows' => [['line' => 1, 'action' => 'create', 'reason' => 'ok']]], json_decode(
                $stdout,
                true,
                512,
                JSON_THROW_ON_ERROR,
            ));
            self::assertSame($before, $this->contentHashes());
        } finally {
            unlink($path);
        }
    }

    public function testInvalidArgumentsAndMissingFileUseStderr(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $sample, '--format=xml']);
        self::assertSame(2, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('valid format', $stderr);

        [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', '/missing-enrolments.csv', '--format=json']);
        self::assertSame(1, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('missing or unreadable', $stderr);

        [$exit, $stdout, $stderr] = $this->runCli(['import', '--format=json']);
        self::assertSame(2, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('file', $stderr);

        [$exit, $stdout, $stderr] = $this->runCli(['import', '--unknown-option']);
        self::assertNotSame(0, $exit);
        self::assertSame('', $stdout);
        self::assertNotSame('', $stderr);
    }

    public function testMalformedFileRollsBackPreviewAndDomainChanges(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cli_test_');
        self::assertNotFalse($path);
        try {
            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
            $content = $header . "\n";
            for ($line = 1; $line <= 60; $line++) {
                $content .= $line . '@example.com,A,B,C,student,2026-01-01T12:00:00,'
                    . "2026-12-01T12:00:00,active,2026-01-01T12:00:00\n";
            }
            file_put_contents($path, $content . "\"unclosed\n");
            $before = $this->state();
            [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $path, '--format=json']);
            self::assertSame(1, $exit);
            self::assertSame('', $stdout);
            self::assertStringContainsString('record 61', $stderr);
            self::assertSame($before, $this->state());
        } finally {
            unlink($path);
        }
    }

    public function testEmptyFileFailsAndHeaderOnlyApplyRequiresConfirmation(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        [$exit, , $stderr] = $this->runCli(['import', '--file', $sample, '--format=json']);
        self::assertSame(0, $exit, $stderr);
        $before = $this->state();

        $path = tempnam(sys_get_temp_dir(), 'cli_empty_');
        self::assertNotFalse($path);
        try {
            [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $path, '--format=json']);
            self::assertSame(1, $exit);
            self::assertSame('', $stdout);
            self::assertStringContainsString('header is empty', $stderr);
            self::assertSame($before, $this->state());

            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
            file_put_contents($path, $header . "\n");
            [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $path, '--dry-run', '--format=json']);
            self::assertSame(0, $exit, $stderr);
            self::assertSame(['rows' => []], json_decode($stdout, true, 512, JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->state());

            [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $path, '--format=json']);
            self::assertSame(1, $exit);
            self::assertSame('', $stdout);
            self::assertStringContainsString('empty snapshot', $stderr);
            $after = $this->state();
            self::assertSame($before['people'], $after['people']);
            self::assertSame($before['courses'], $after['courses']);
            self::assertSame($before['enrolments'], $after['enrolments']);
            self::assertSame($before['revision'], $after['revision']);
            self::assertSame($before['import_jobs'] + 1, $after['import_jobs']);

            [$exit, $stdout, $stderr] = $this->runCli([
                'import', '--file', $path, '--format=json', '--allow-empty-snapshot',
            ]);
            self::assertSame(0, $exit, $stderr);
            self::assertSame(['rows' => []], json_decode($stdout, true, 512, JSON_THROW_ON_ERROR));
            self::assertSame(0, $this->state()['enrolments']);
            self::assertSame($before['revision'] + 1, $this->state()['revision']);
        } finally {
            unlink($path);
        }
    }

    public function testTextOutputAndDatabaseFailure(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        [$exit, $stdout, $stderr] = $this->runCli(['import', '--file', $sample, '--dry-run', '--format=text']);
        self::assertSame(0, $exit, $stderr);
        self::assertStringStartsWith("1 create ok\n", $stdout);
        self::assertSame('', $stderr);

        [$exit, $stdout, $stderr] = $this->runCli(
            ['import', '--file', $sample, '--dry-run', '--format=json'],
            ['DB_PORT' => '1'],
        );
        self::assertSame(1, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('database or processing error', $stderr);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $overrides
     * @return array{int, string, string}
     */
    private function runCli(array $arguments, array $overrides = []): array
    {
        $environment = getenv();
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $key) {
            $environment['DB_' . $key] = $environment['TEST_DB_' . $key];
        }
        $environment['PGOPTIONS'] = '-c search_path=' . $this->schema;
        $environment = array_replace($environment, $overrides);
        $pipes = [];
        $process = proc_open(
            array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/sync'], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $environment,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the CLI test process.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Could not read CLI test output.');
        }
        return [$exit, $stdout, $stderr];
    }

    /** @return array{people: int, courses: int, enrolments: int, import_jobs: int, import_rows: int, revision: int} */
    private function state(): array
    {
        $state = [];
        foreach (['people', 'courses', 'enrolments', 'import_jobs', 'import_rows'] as $table) {
            $state[$table] = (int) $this->connection->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        $state['revision'] = (int) $this->connection->query('SELECT revision FROM sync_state')->fetchColumn();
        return $state;
    }

    /** @return array<string, string> */
    private function contentHashes(): array
    {
        $hashes = [];
        foreach (['people', 'courses', 'enrolments', 'import_jobs', 'import_rows', 'sync_state'] as $table) {
            $statement = $this->connection->query(
                "SELECT md5(COALESCE(string_agg(row_to_json(t)::text, ',' ORDER BY row_to_json(t)::text), '')) FROM "
                . $table . ' t'
            );
            $value = $statement->fetchColumn();
            if (!is_string($value)) {
                throw new RuntimeException('Could not fingerprint test data.');
            }
            $hashes[$table] = $value;
        }
        return $hashes;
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
