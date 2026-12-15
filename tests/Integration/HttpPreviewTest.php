<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\SchemaManager;
use App\Http\ApplicationFactory;
use App\Http\UploadException;
use App\Http\UploadPreviewService;
use App\Import\ImportRunner;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Throwable;

final class HttpPreviewTest extends TestCase
{
    private PDO $connection;
    private string $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->testConnection();
        $this->schema = 'http_test_' . bin2hex(random_bytes(8));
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

    public function testUploadSummaryAndPaginatedFilteredRows(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $upload = new UploadedFile($sample, 'C:\\private\\sample.csv', 'text/csv', filesize($sample));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
            ->withUploadedFiles(['file' => $upload]);
        $response = $this->app()->handle($request);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $created = $this->json($response);
        self::assertSame('previewed', $created['status']);
        self::assertIsInt($created['id']);
        $id = $created['id'];
        self::assertSame(0, $this->tableCount('people'));
        self::assertSame(0, $this->tableCount('enrolments'));
        self::assertSame(1, $this->tableCount('import_jobs'));

        $summary = $this->json($this->get('/api/imports/' . $id));
        self::assertSame('sample.csv', $summary['filename']);
        self::assertSame('previewed', $summary['status']);
        self::assertSame(36, $summary['total']);
        self::assertSame(
            ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            $summary['counts'],
        );

        $first = $this->json($this->get('/api/imports/' . $id . '/rows', ['page' => '1', 'limit' => '5']));
        $second = $this->json($this->get('/api/imports/' . $id . '/rows', ['page' => '2', 'limit' => '5']));
        self::assertSame(36, $first['total']);
        self::assertSame([1, 2, 3, 4, 5], array_column($first['rows'], 'line'));
        self::assertSame([6, 7, 8, 9, 10], array_column($second['rows'], 'line'));
        self::assertSame('invalid_email', $first['rows'][4]['reason']);
        self::assertNotEmpty($first['rows'][4]['validation_errors']);
        self::assertArrayHasKey('enrolment', $first['rows'][0]['change_details']);
        $skips = $this->json($this->get(
            '/api/imports/' . $id . '/rows',
            ['action' => 'skip', 'limit' => '1', 'page' => '2'],
        ));
        self::assertSame(2, $skips['total']);
        self::assertSame([10], array_column($skips['rows'], 'line'));
        $conflicts = $this->json($this->get('/api/imports/' . $id . '/rows', ['action' => 'conflict']));
        self::assertSame([15, 16], array_column($conflicts['rows'], 'line'));
    }

    public function testRejectsMissingOversizedAndMalformedUploadsWithoutJobs(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview');
        self::assertSame(400, $this->app()->handle($request)->getStatusCode());
        $response = $this->app()->handle($request->withHeader('Content-Length', '115343361'));
        self::assertSame(413, $response->getStatusCode());
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $tooLarge = new UploadedFile($sample, 'sample.csv', 'text/csv', 104857601);
        $response = $this->app()->handle($request->withUploadedFiles(['file' => $tooLarge]));
        self::assertSame(413, $response->getStatusCode());
        $phpRejected = new UploadedFile($sample, 'sample.csv', 'text/csv', null, UPLOAD_ERR_INI_SIZE);
        $response = $this->app()->handle($request->withUploadedFiles(['file' => $phpRejected]));
        self::assertSame(413, $response->getStatusCode());

        $path = tempnam(sys_get_temp_dir(), 'http_bad_');
        self::assertNotFalse($path);
        try {
            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
            $content = $header . "\n";
            for ($line = 1; $line <= 60; $line++) {
                $content .= $line . '@example.com,A,B,C,student,2026-01-01T12:00:00,'
                    . "2026-12-01T12:00:00,active,2026-01-01T12:00:00\n";
            }
            file_put_contents($path, $content . "\"unclosed\n");
            $bad = new UploadedFile($path, 'bad.csv', 'text/csv', filesize($path));
            $response = $this->app()->handle($request->withUploadedFiles(['file' => $bad]));
            self::assertSame(422, $response->getStatusCode());
            self::assertStringContainsString('record 61', $this->json($response)['error']);
            self::assertSame(0, $this->tableCount('import_jobs'));
        } finally {
            unlink($path);
        }
    }

    public function testSuccessfulUploadCleansTemporaryFile(): void
    {
        $directory = sys_get_temp_dir() . '/upload_test_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
            $upload = new UploadedFile($sample, 'sample.csv', 'text/csv', filesize($sample));
            $service = new UploadPreviewService(
                fn (): ImportRunner => new ImportRunner($this->connection),
                104857600,
                $directory,
            );
            self::assertGreaterThan(0, $service->preview($upload));
            self::assertSame(['.', '..'], scandir($directory));
            self::assertSame(1, $this->tableCount('import_jobs'));
            self::assertSame(0, $this->tableCount('enrolments'));
        } finally {
            rmdir($directory);
        }
    }

    public function testStreamingLimitRejectsMisreportedSizeAndCleansTemporaryFile(): void
    {
        $directory = sys_get_temp_dir() . '/upload_test_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
            $upload = new UploadedFile($sample, 'sample.csv', 'text/csv', 0);
            try {
                (new UploadPreviewService(fn (): ImportRunner => new ImportRunner($this->connection), 16, $directory))
                    ->preview($upload);
                self::fail('Upload over the streaming limit should fail.');
            } catch (UploadException $exception) {
                self::assertSame(413, $exception->getCode());
            }
            self::assertSame(['.', '..'], scandir($directory));
            self::assertSame(0, $this->tableCount('import_jobs'));
        } finally {
            rmdir($directory);
        }
    }

    public function testRejectsInvalidFiltersAndUnknownJobs(): void
    {
        self::assertSame(404, $this->get('/api/imports/999999999')->getStatusCode());
        self::assertSame(404, $this->get('/api/imports/999999999/rows')->getStatusCode());
        self::assertSame(400, $this->get('/api/imports/1/rows', ['limit' => '101'])->getStatusCode());
        self::assertSame(400, $this->get('/api/imports/1/rows', ['page' => '0'])->getStatusCode());
        self::assertSame(400, $this->get('/api/imports/1/rows', ['action' => 'unknown'])->getStatusCode());
        self::assertSame(400, $this->get('/api/imports/9999999999999999999999999')->getStatusCode());
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/imports/1/rows')
            ->withQueryParams(['action' => ['skip']]);
        self::assertSame(400, $this->app()->handle($request)->getStatusCode());
    }

    public function testInvalidRawBytesDoNotBreakJsonResponses(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_bytes_');
        self::assertNotFalse($path);
        try {
            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';
            $times = ',B,C,student,2026-01-01T12:00:00,2026-12-01T12:00:00,active,2026-01-01T12:00:00,';
            file_put_contents($path, $header . "\nvalid@example.com,A" . $times . "\xFF\n"
                . "bad@example.com,\xFF" . $times . "note\n");
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => new UploadedFile($path, 'bytes.csv', 'text/csv', filesize($path))]);
            $response = $this->app()->handle($request);
            self::assertSame(201, $response->getStatusCode());
            $id = $this->json($response)['id'];
            $rows = $this->json($this->get('/api/imports/' . $id . '/rows'))['rows'];
            self::assertSame(['create', 'skip'], array_column($rows, 'action'));
            self::assertSame('missing_field', $rows[1]['reason']);
            self::assertSame('first_name', $rows[1]['validation_errors'][0]['field']);
        } finally {
            unlink($path);
        }
    }

    public function testLargePreviewPageIsHandledWithinMemoryLimit(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_large_');
        self::assertNotFalse($path);
        $file = fopen($path, 'wb');
        self::assertNotFalse($file);
        try {
            $header = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at',
                'ends_at', 'status', 'source_updated_at'];
            fputcsv($file, $header, ',', '"', '', "\n");
            for ($line = 1; $line <= 12; $line++) {
                $row = [$line . '@example.com', str_repeat('N', 262144), 'Person', 'Course', 'student',
                    '2026-01-01T12:00:00', '2026-12-01T12:00:00', 'active', '2026-01-01T12:00:00'];
                fputcsv($file, $row, ',', '"', '', "\n");
            }
            fclose($file);
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => new UploadedFile($path, 'large.csv', 'text/csv', filesize($path))]);
            $response = $this->app()->handle($request);
            self::assertSame(201, $response->getStatusCode());
            $id = $this->json($response)['id'];
            $page = $this->get('/api/imports/' . $id . '/rows', ['limit' => '100']);
            self::assertSame(200, $page->getStatusCode());
            self::assertGreaterThan(2097152, $page->getBody()->getSize());
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            unlink($path);
        }
    }

    public function testRealMultipartHttpPreview(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        fclose($listener);

        $environment = getenv();
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $key) {
            $environment['DB_' . $key] = $environment['TEST_DB_' . $key];
        }
        $environment['PGOPTIONS'] = '-c search_path=' . $this->schema;
        $root = dirname(__DIR__, 2);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/public/index.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            $environment,
        );
        self::assertIsResource($server);
        try {
            $ready = false;
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline) {
                $socket = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);
                if ($socket !== false) {
                    fclose($socket);
                    $ready = true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($ready, 'Test HTTP server did not start.');
            $sample = file_get_contents($root . '/sample/enrolments_sample.csv');
            self::assertNotFalse($sample);
            $boundary = 'test' . bin2hex(random_bytes(8));
            $body = '--' . $boundary . "\r\n"
                . "Content-Disposition: form-data; name=\"file\"; filename=\"sample.csv\"\r\n"
                . "Content-Type: text/csv\r\n\r\n" . $sample . "\r\n--" . $boundary . "--\r\n";
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => 'Content-Type: multipart/form-data; boundary=' . $boundary,
                'content' => $body,
                'timeout' => 30,
                'ignore_errors' => true,
            ]]);
            $url = 'http://127.0.0.1:' . $port;
            $response = file_get_contents($url . '/api/imports/preview', false, $context);
            self::assertNotFalse($response);
            self::assertStringContainsString('201', $http_response_header[0] ?? '');
            $created = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('previewed', $created['status']);
            $summary = file_get_contents($url . '/api/imports/' . $created['id']);
            self::assertNotFalse($summary);
            $decoded = json_decode($summary, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(36, $decoded['total']);
            $page = file_get_contents($url . '/api/imports/' . $created['id'] . '/rows?action=skip&limit=1&page=2');
            self::assertNotFalse($page);
            $decodedPage = json_decode($page, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([10], array_column($decodedPage['rows'], 'line'));
            self::assertSame(0, $this->tableCount('enrolments'));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path)->withQueryParams($query);
        return $this->app()->handle($request);
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /** @return \Slim\App<null> */
    private function app(): \Slim\App
    {
        return (new ApplicationFactory(fn (): PDO => $this->connection))->create();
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
