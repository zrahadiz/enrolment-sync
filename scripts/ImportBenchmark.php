<?php

declare(strict_types=1);

namespace Benchmark;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\SchemaManager;
use PDO;
use RuntimeException;

final class ImportBenchmark
{
    private PDO $connection;
    private string $schema;
    private string $directory;
    /** @var array<string, string> */
    private array $environment;

    public function run(int $count): void
    {
        if ($count < 10 || ini_parse_quantity((string) ini_get('memory_limit')) !== 134217728) {
            throw new RuntimeException('Benchmark requires at least 10 rows and a 128M PHP memory limit.');
        }
        $this->environment = $this->environment();
        $config = new DatabaseConfig(
            $this->environment['TEST_DB_HOST'],
            (int) $this->environment['TEST_DB_PORT'],
            $this->environment['TEST_DB_NAME'],
            $this->environment['TEST_DB_USER'],
            $this->environment['TEST_DB_PASSWORD'],
        );
        $this->connection = (new ConnectionFactory($config))->create();
        $identity = $this->connection->query(
            'SELECT current_database() AS database, current_user AS username'
        )->fetch();
        if (!is_array($identity) || $identity['database'] !== 'sync_test' || $identity['username'] !== 'sync_test') {
            throw new RuntimeException('Unsafe benchmark database connection.');
        }

        $this->schema = 'benchmark_' . bin2hex(random_bytes(8));
        $this->directory = sys_get_temp_dir() . '/sync_benchmark_' . bin2hex(random_bytes(8));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not create private benchmark directory.');
        }
        $schemaCreated = false;
        try {
            $this->connection->exec('CREATE SCHEMA ' . $this->schema);
            $schemaCreated = true;
            $this->connection->exec('SET search_path TO ' . $this->schema);
            (new SchemaManager($this->connection, dirname(__DIR__) . '/database/schema.sql'))->createSchema();
            $this->environment['PGOPTIONS'] = '-c search_path=' . $this->schema;
            $this->environment['TMPDIR'] = $this->directory;
            foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $key) {
                $this->environment['DB_' . $key] = $this->environment['TEST_DB_' . $key];
            }

            $file = $this->directory . '/input.csv';
            fwrite(STDOUT, "Generating {$count} synthetic records.\n");
            $this->generate($file, $count);
            $before = $this->databaseState();
            fwrite(STDOUT, "Running CLI dry run.\n");
            $preview = $this->runCli($file, true, $count);
            if ($before !== $this->databaseState()) {
                throw new RuntimeException('Dry run changed the benchmark database.');
            }
            fwrite(STDOUT, "Running CLI apply.\n");
            $apply = $this->runCli($file, false, $count);
            $after = $this->databaseState();
            if (
                $after['people'] !== $count - 4 || $after['enrolments'] !== $count - 4
                || $after['import_jobs'] !== 1 || $after['import_rows'] !== $count || $after['revision'] !== 1
            ) {
                throw new RuntimeException('Applied database state did not match the expected results.');
            }
            fwrite(STDOUT, json_encode([
                'records' => $count,
                'expected' => ['create' => $count - 4, 'skip' => 2, 'conflict' => 2],
                'dry_run' => $preview,
                'apply' => $apply,
                'database' => $after,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
        } finally {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            try {
                if ($schemaCreated) {
                    $this->connection->exec('DROP SCHEMA ' . $this->schema . ' CASCADE');
                }
            } finally {
                $this->cleanupDirectory();
            }
        }
    }

    private function generate(string $path, int $count): void
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('Could not create benchmark fixture.');
        }
        try {
            $header = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at',
                'ends_at', 'status', 'source_updated_at'];
            if (fputcsv($file, $header, ',', '"', '', "\n") === false) {
                throw new RuntimeException('Could not write benchmark header.');
            }
            for ($line = 1; $line <= $count; $line++) {
                $email = 'person' . $line . '@example.test';
                $course = 'COURSE-' . ($line % 100);
                $role = 'student';
                $updated = '2026-01-02T13:00:00';
                if ($line === 1 || $line === $count) {
                    $email = 'conflict@example.test';
                    $course = 'COURSE-0';
                    $role = $line === 1 ? 'student' : 'teacher';
                } elseif ($line === 2 || $line === $count - 1) {
                    $email = 'stale@example.test';
                    $course = 'COURSE-1';
                    $updated = $line === 2 ? $updated : '2026-01-01T13:00:00';
                } elseif ($line === 3 || $line === $count - 2) {
                    $email = 'duplicate@example.test';
                    $course = 'COURSE-2';
                    $updated = $line === 3 ? $updated : '2026-01-03T13:00:00';
                }
                $row = [$email, 'Synthetic', 'Person', $course, $role, '2026-02-01T13:00:00',
                    '2026-11-01T13:00:00', 'active', $updated];
                if (fputcsv($file, $row, ',', '"', '', "\n") === false) {
                    throw new RuntimeException('Could not write benchmark fixture.');
                }
            }
        } finally {
            fclose($file);
        }
    }

    /** @return array{wall_seconds: float, php_seconds: float, peak_bytes: int, memory_limit: string} */
    private function runCli(string $path, bool $dryRun, int $count): array
    {
        $output = $this->directory . ($dryRun ? '/preview.json' : '/apply.json');
        $command = [PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/benchmark-metrics.php',
            dirname(__DIR__) . '/bin/sync', 'import', '--file', $path, '--format=json'];
        if ($dryRun) {
            $command[] = '--dry-run';
        }
        $pipes = [];
        $started = microtime(true);
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'],
            2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $this->environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start benchmark CLI.');
        }
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $wall = microtime(true) - $started;
        if ($stderr === false || $exit !== 0) {
            throw new RuntimeException('Benchmark CLI failed: ' . substr((string) $stderr, 0, 1000));
        }
        if (preg_match('/BENCHMARK_METRICS=(\{[^\r\n]+\})/', $stderr, $match) !== 1) {
            throw new RuntimeException('Benchmark CLI did not report memory metrics.');
        }
        $metrics = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($metrics) || ini_parse_quantity((string) $metrics['memory_limit']) !== 134217728) {
            throw new RuntimeException('Benchmark CLI did not use the required memory limit.');
        }
        $this->verifyOutput($output, $count);
        return [
            'wall_seconds' => $wall,
            'php_seconds' => (float) $metrics['php_seconds'],
            'peak_bytes' => (int) $metrics['peak_bytes'],
            'memory_limit' => (string) $metrics['memory_limit'],
        ];
    }

    private function verifyOutput(string $path, int $count): void
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Could not read benchmark output.');
        }
        try {
            if (fread($file, 9) !== '{"rows":[') {
                throw new RuntimeException('Benchmark JSON has an invalid prefix.');
            }
            for ($line = 1; $line <= $count; $line++) {
                if ($line > 1 && fgetc($file) !== ',') {
                    throw new RuntimeException('Benchmark JSON has an invalid row separator.');
                }
                $record = '';
                do {
                    $byte = fgetc($file);
                    if ($byte === false || strlen($record) >= 256) {
                        throw new RuntimeException('Benchmark JSON has an invalid row.');
                    }
                    $record .= $byte;
                } while ($byte !== '}');
                $row = json_decode($record, true, 512, JSON_THROW_ON_ERROR);
                $expected = match ($line) {
                    1, $count => ['conflict', 'role_conflict_in_file'],
                    $count - 1 => ['skip', 'stale_source'],
                    $count - 2 => ['skip', 'duplicate_in_file'],
                    default => ['create', 'ok'],
                };
                if ($row !== ['line' => $line, 'action' => $expected[0], 'reason' => $expected[1]]) {
                    throw new RuntimeException('Benchmark result did not match the expected classification.');
                }
            }
            if (fread($file, 2) !== ']}') {
                throw new RuntimeException('Benchmark JSON has an invalid suffix.');
            }
            while (($byte = fgetc($file)) !== false) {
                if (!in_array($byte, [" ", "\t", "\r", "\n"], true)) {
                    throw new RuntimeException('Benchmark JSON has an invalid suffix.');
                }
            }
        } finally {
            fclose($file);
        }
    }

    /** @return array{people: int, courses: int, enrolments: int, import_jobs: int, import_rows: int, revision: int} */
    private function databaseState(): array
    {
        $state = [];
        foreach (['people', 'courses', 'enrolments', 'import_jobs', 'import_rows'] as $table) {
            $state[$table] = (int) $this->connection->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        $state['revision'] = (int) $this->connection->query('SELECT revision FROM sync_state')->fetchColumn();
        return $state;
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        $environment = getenv();
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $key) {
            if (!isset($environment['TEST_DB_' . $key]) || $environment['TEST_DB_' . $key] === '') {
                throw new RuntimeException('Benchmark test database configuration is incomplete.');
            }
        }
        if ($environment['TEST_DB_NAME'] !== 'sync_test' || $environment['TEST_DB_USER'] !== 'sync_test') {
            throw new RuntimeException('Benchmark requires the dedicated sync_test database and role.');
        }
        return $environment;
    }

    private function cleanupDirectory(): void
    {
        $files = scandir($this->directory);
        if ($files === false) {
            throw new RuntimeException('Could not inspect benchmark directory for cleanup.');
        }
        foreach ($files as $file) {
            if ($file !== '.' && $file !== '..' && !unlink($this->directory . '/' . $file)) {
                throw new RuntimeException('Could not remove benchmark temporary file.');
            }
        }
        if (!rmdir($this->directory)) {
            throw new RuntimeException('Could not remove benchmark directory.');
        }
    }
}
