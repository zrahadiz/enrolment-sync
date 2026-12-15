<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\SchemaManager;
use App\Http\ApplicationFactory;
use App\Staging\ImportJobRepository;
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
        self::assertSame('john@example.com@example.com', $first['rows'][4]['raw_fields']['email']);
        self::assertSame('Mei', $first['rows'][4]['raw_fields']['first_name']);
        self::assertArrayNotHasKey('raw_fields', $first['rows'][0]);
        self::assertArrayHasKey('enrolment', $first['rows'][0]['change_details']);
        $skips = $this->json($this->get(
            '/api/imports/' . $id . '/rows',
            ['action' => 'skip', 'limit' => '1', 'page' => '2'],
        ));
        self::assertSame(2, $skips['total']);
        self::assertSame([10], array_column($skips['rows'], 'line'));
        $conflicts = $this->json($this->get('/api/imports/' . $id . '/rows', ['action' => 'conflict']));
        self::assertSame([15, 16], array_column($conflicts['rows'], 'line'));
        $accepted = $this->json($this->get(
            '/api/imports/' . $id . '/rows',
            ['group' => 'accepted', 'limit' => '5', 'page' => '2'],
        ));
        self::assertSame(32, $accepted['total']);
        self::assertSame([7, 8, 9, 11, 12], array_column($accepted['rows'], 'line'));
        $rejected = $this->json($this->get(
            '/api/imports/' . $id . '/rows',
            ['group' => 'rejected', 'limit' => '2', 'page' => '2'],
        ));
        self::assertSame(4, $rejected['total']);
        self::assertSame([15, 16], array_column($rejected['rows'], 'line'));
        $rejectedSkips = $this->json($this->get(
            '/api/imports/' . $id . '/rows',
            ['group' => 'rejected', 'action' => 'skip'],
        ));
        self::assertSame(2, $rejectedSkips['total']);
        self::assertSame([5, 10], array_column($rejectedSkips['rows'], 'line'));
    }

    public function testSnapshotPreviewListsMissingEnrolmentsAndWithholdsUnsafeRemovals(): void
    {
        $person = $this->connection->query(
            "INSERT INTO people (email, first_name, last_name, source_updated_at)
             VALUES ('snapshot@example.test', 'Example', 'Person', '2026-01-01T00:00:00Z') RETURNING id"
        )->fetchColumn();
        for ($i = 1; $i <= 12; $i++) {
            $course = $this->connection->query(
                "INSERT INTO courses (course_code) VALUES ('SNAP-" . $i . "') RETURNING id"
            )->fetchColumn();
            $statement = $this->connection->prepare(
                "INSERT INTO enrolments (person_id, course_id, role, status, starts_at, ends_at, source_updated_at)
                 VALUES (?, ?, 'student', 'active', '2026-01-01T00:00:00Z',
                    '2026-12-01T00:00:00Z', '2026-01-01T00:00:00Z')"
            );
            $statement->execute([$person, $course]);
        }
        $header = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";
        $row = "snapshot@example.test,Example,Person,SNAP-1,student,2026-01-01T12:00:00,"
            . "2026-12-01T12:00:00,active,2026-01-02T12:00:00\n";
        $path = tempnam(sys_get_temp_dir(), 'snapshot_test_');
        self::assertNotFalse($path);
        try {
            file_put_contents($path, $header . $row);
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview');
            $upload = new UploadedFile($path, 'snapshot.csv', 'text/csv', filesize($path));
            $preview = $this->app()->handle($request->withUploadedFiles(['file' => $upload]));
            self::assertSame(201, $preview->getStatusCode());
            $id = $this->json($preview)['id'];
            $summary = $this->json($this->get('/api/imports/' . $id));
            self::assertSame(['status' => 'allowed', 'total' => 11], $summary['snapshot_preview']);
            $first = $this->json($this->get('/api/imports/' . $id . '/removals'));
            $second = $this->json($this->get('/api/imports/' . $id . '/removals', ['page' => '2']));
            self::assertCount(10, $first['rows']);
            self::assertCount(1, $second['rows']);
            self::assertSame('SNAP-12', $second['rows'][0]['course_code']);
            self::assertSame(12, $this->tableCount('enrolments'));
            self::assertSame(400, $this->get('/api/imports/' . $id . '/removals', ['limit' => '11'])->getStatusCode());
            $this->connection->exec("UPDATE enrolments SET role = 'teacher' WHERE id = "
                . (int) $second['rows'][0]['enrolment_id']);
            $saved = $this->json($this->get('/api/imports/' . $id . '/removals', ['page' => '2']));
            self::assertSame('student', $saved['rows'][0]['role']);

            file_put_contents($path, $header . $row . "invalid,A,B,X,student,2026-01-01T12:00:00,"
                . "2026-12-01T12:00:00,active,2026-01-01T12:00:00\n");
            clearstatcache(true, $path);
            $upload = new UploadedFile($path, 'invalid.csv', 'text/csv', filesize($path));
            $invalid = $this->app()->handle($request->withUploadedFiles(['file' => $upload]));
            self::assertSame(201, $invalid->getStatusCode());
            $invalidId = $this->json($invalid)['id'];
            $invalidSummary = $this->json($this->get('/api/imports/' . $invalidId));
            self::assertSame(['status' => 'withheld', 'total' => 11], $invalidSummary['snapshot_preview']);

            $staleRow = str_replace('2026-01-02T12:00:00', '2025-12-01T12:00:00', $row);
            file_put_contents($path, $header . $staleRow);
            clearstatcache(true, $path);
            $upload = new UploadedFile($path, 'stale.csv', 'text/csv', filesize($path));
            $stale = $this->app()->handle($request->withUploadedFiles(['file' => $upload]));
            self::assertSame(201, $stale->getStatusCode());
            $staleSummary = $this->json($this->get('/api/imports/' . $this->json($stale)['id']));
            self::assertSame(['status' => 'withheld', 'total' => 11], $staleSummary['snapshot_preview']);

            file_put_contents($path, $header);
            clearstatcache(true, $path);
            $upload = new UploadedFile($path, 'empty.csv', 'text/csv', filesize($path));
            $empty = $this->app()->handle($request->withUploadedFiles(['file' => $upload]));
            self::assertSame(201, $empty->getStatusCode());
            $emptySummary = $this->json($this->get('/api/imports/' . $this->json($empty)['id']));
            self::assertSame(['status' => 'empty', 'total' => 12], $emptySummary['snapshot_preview']);
            self::assertSame(12, $this->tableCount('enrolments'));
        } finally {
            unlink($path);
        }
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
        self::assertSame(400, $this->get('/api/imports/1/rows', ['group' => 'unknown'])->getStatusCode());
        self::assertSame(400, $this->get('/api/imports/9999999999999999999999999')->getStatusCode());
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/imports/1/rows')
            ->withQueryParams(['action' => ['skip']]);
        self::assertSame(400, $this->app()->handle($request)->getStatusCode());
    }

    public function testApplyIsRepeatableAndOutdatedPreviewReturnsConflict(): void
    {
        $first = $this->samplePreview();
        $second = $this->samplePreview();
        $applied = $this->apply($first);
        self::assertSame(200, $applied->getStatusCode());
        $body = $this->json($applied);
        self::assertSame('applied', $body['status']);
        self::assertFalse($body['already_applied']);
        self::assertTrue($body['domain_changed']);
        self::assertSame(1, $body['revision']);
        self::assertSame(32, $this->tableCount('enrolments'));

        $repeat = $this->json($this->apply($first));
        self::assertTrue($repeat['already_applied']);
        self::assertFalse($repeat['domain_changed']);
        self::assertSame(1, $repeat['revision']);
        $outdated = $this->apply($second);
        self::assertSame(409, $outdated->getStatusCode());
        self::assertSame('outdated', $this->json($outdated)['status']);
        self::assertSame('outdated', $this->json($this->get('/api/imports/' . $second))['status']);
        self::assertSame(32, $this->tableCount('enrolments'));
    }

    public function testConflictRowsRemainRejectedWhenOtherRowsAreApplied(): void
    {
        $job = $this->samplePreview();
        $conflicts = $this->json($this->get('/api/imports/' . $job . '/rows', ['action' => 'conflict']));
        self::assertSame([15, 16], array_column($conflicts['rows'], 'line'));
        self::assertSame(
            ['role_conflict_in_file', 'role_conflict_in_file'],
            array_column($conflicts['rows'], 'reason'),
        );
        self::assertCount(5, $this->csv((string) $this->get('/api/imports/' . $job . '/rejects.csv')->getBody()));
        self::assertSame(200, $this->apply($job)->getStatusCode());
        self::assertSame(32, $this->tableCount('enrolments'));
        self::assertSame(404, $this->get('/api/imports/' . $job . '/conflicts/next')->getStatusCode());
    }

    public function testPreviouslySelectedConflictMakesPreviewOutdated(): void
    {
        $job = $this->samplePreview();
        $statement = $this->connection->prepare(
            'INSERT INTO import_conflict_resolutions (import_job_id, group_line_number, selected_line_number)
             VALUES (?, 15, 15)'
        );
        $statement->execute([$job]);
        $result = $this->apply($job);
        self::assertSame(409, $result->getStatusCode());
        self::assertSame('outdated', $this->json($result)['status']);
        self::assertSame(0, $this->tableCount('enrolments'));
    }

    public function testApplyAndRejectErrorsAreClear(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/1/apply');
        self::assertSame(415, $this->app()->handle($request)->getStatusCode());
        $request = $request->withHeader('Content-Type', 'text/plain');
        self::assertSame(415, $this->app()->handle($request)->getStatusCode());
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/999999999/apply')
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
        self::assertSame(404, $this->app()->handle($request)->getStatusCode());
        self::assertSame(400, $this->apply(0)->getStatusCode());
        self::assertSame(404, $this->apply(999999999)->getStatusCode());
        self::assertSame(404, $this->get('/api/imports/999999999/rejects.csv')->getStatusCode());
        $job = (new ImportJobRepository($this->connection))->create('pending.csv', str_repeat('a', 64));
        self::assertSame(409, $this->apply($job)->getStatusCode());
    }

    public function testEmptySnapshotRequiresBooleanConfirmationOverHttp(): void
    {
        self::assertSame(200, $this->apply($this->samplePreview())->getStatusCode());
        $path = tempnam(sys_get_temp_dir(), 'snapshot_empty_');
        self::assertNotFalse($path);
        try {
            file_put_contents($path, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,"
                . "source_updated_at\n");
            $upload = new UploadedFile($path, 'empty.csv', 'text/csv', filesize($path));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => $upload]);
            $preview = $this->app()->handle($request);
            self::assertSame(201, $preview->getStatusCode());
            $job = $this->json($preview)['id'];
            self::assertSame(409, $this->apply($job)->getStatusCode());
            self::assertSame(32, $this->tableCount('enrolments'));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/' . $job . '/apply')
                ->withHeader('Content-Type', 'application/json');
            $request->getBody()->write('{"confirm_empty_snapshot":"true"}');
            self::assertSame(400, $this->app()->handle($request)->getStatusCode());
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/' . $job . '/apply')
                ->withHeader('Content-Type', 'application/json');
            $request->getBody()->write('{"confirm_empty_snapshot":true}');
            $result = $this->app()->handle($request);
            self::assertSame(200, $result->getStatusCode());
            self::assertSame(32, $this->json($result)['removed']);
            self::assertSame(0, $this->tableCount('enrolments'));
        } finally {
            unlink($path);
        }
    }

    public function testRejectDownloadIncludesSkippedAndConflictingRows(): void
    {
        $job = $this->samplePreview();
        $response = $this->get('/api/imports/' . $job . '/rejects.csv');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="rejects.csv"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $rows = $this->csv((string) $response->getBody());
        self::assertCount(5, $rows);
        self::assertSame('email', $rows[0][0]);
        self::assertSame('notes', $rows[0][9]);
        self::assertSame('reason', $rows[0][10]);
        self::assertSame('john@example.com@example.com', $rows[1][0]);
        self::assertSame('user10@example.com', $rows[2][0]);
        self::assertSame('user15@example.com', $rows[3][0]);
        self::assertSame('USER15@EXAMPLE.COM', $rows[4][0]);
        self::assertStringContainsString('Record 5: Invalid email address (invalid_email)', $rows[1][10]);
        self::assertStringContainsString('email: Email address is invalid.', $rows[1][10]);
        self::assertStringContainsString('role_conflict_in_file', $rows[3][10]);
    }

    public function testRejectCsvEscapesFormulasAndPreservesInvalidBytes(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_reject_');
        self::assertNotFalse($path);
        $file = fopen($path, 'wb');
        self::assertNotFalse($file);
        try {
            $header = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at',
                'status', 'source_updated_at', '=header', "raw\xFF", 'nul', 'dash', 'unicode'];
            $row = ['invalid', " \t=2+2", '@Name', 'C', 'student', '2026-01-01T12:00:00',
                '2026-12-01T12:00:00', 'active', '2026-01-01T12:00:00', '+cmd', "\xF8", "\0A",
                '-42', "\u{00A0}=1+2"];
            fputcsv($file, $header, ',', '"', '', "\n");
            fputcsv($file, $row, ',', '"', '', "\n");
            fwrite($file, "\n");
            fclose($file);
            $upload = new UploadedFile($path, 'rejects.csv', 'text/csv', filesize($path));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => $upload]);
            $response = $this->app()->handle($request);
            self::assertSame(201, $response->getStatusCode());
            $job = $this->json($response)['id'];
            $download = $this->get('/api/imports/' . $job . '/rejects.csv');
            self::assertSame(200, $download->getStatusCode());
            $content = (string) $download->getBody();
            self::assertTrue(mb_check_encoding($content, 'UTF-8'));
            self::assertStringNotContainsString("\0", $content);
            $rows = $this->csv($content);
            self::assertCount(3, $rows);
            self::assertSame("'=header", $rows[0][9]);
            self::assertSame(base64_encode("raw\xFF"), $rows[0][10]);
            self::assertSame('reason', $rows[0][14]);
            self::assertSame("' \t=2+2", $rows[1][1]);
            self::assertSame("'@Name", $rows[1][2]);
            self::assertSame("'+cmd", $rows[1][9]);
            self::assertSame("'+A==", $rows[1][10]);
            self::assertSame(base64_encode("\0A"), $rows[1][11]);
            self::assertSame("'-42", $rows[1][12]);
            self::assertSame("'\u{00A0}=1+2", $rows[1][13]);
            self::assertStringContainsString('base64 input columns: 11,12', $rows[1][14]);
            self::assertStringContainsString('spreadsheet-escaped input columns: 2,3,10,11,13,14', $rows[1][14]);
            self::assertStringContainsString('base64 header columns: 11', $rows[1][14]);
            self::assertStringContainsString('spreadsheet-escaped header columns: 10', $rows[1][14]);
            self::assertSame("\xF8", base64_decode(substr($rows[1][10], 1), true));
            self::assertSame(array_fill(0, 14, ''), array_slice($rows[2], 0, 14));
            self::assertStringContainsString('Blank record', $rows[2][14]);
            self::assertCount(15, $rows[2]);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            unlink($path);
        }
    }

    public function testHeaderOnlyPreviewProducesMetadataOnlyRejectHeader(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_header_');
        self::assertNotFalse($path);
        try {
            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
            file_put_contents($path, $header . "\n");
            $upload = new UploadedFile($path, 'header.csv', 'text/csv', filesize($path));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => $upload]);
            $preview = $this->app()->handle($request);
            self::assertSame(201, $preview->getStatusCode());
            $job = $this->json($preview)['id'];
            $response = $this->get('/api/imports/' . $job . '/rejects.csv');
            self::assertSame(200, $response->getStatusCode());
            $rows = $this->csv((string) $response->getBody());
            self::assertCount(1, $rows);
            self::assertSame(['reason'], $rows[0]);
        } finally {
            unlink($path);
        }
    }

    public function testPreviewWithoutRejectsStillIncludesInputHeaders(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_valid_');
        self::assertNotFalse($path);
        try {
            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
            $row = 'a@example.com,A,B,C,student,2026-01-01T12:00:00,2026-12-01T12:00:00,active,2026-01-01T12:00:00';
            file_put_contents($path, $header . "\n" . $row . "\n");
            $upload = new UploadedFile($path, 'valid.csv', 'text/csv', filesize($path));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => $upload]);
            $preview = $this->app()->handle($request);
            self::assertSame(201, $preview->getStatusCode());
            $response = $this->get('/api/imports/' . $this->json($preview)['id'] . '/rejects.csv');
            $rows = $this->csv((string) $response->getBody());
            self::assertCount(1, $rows);
            self::assertSame('email', $rows[0][0]);
            self::assertSame('reason', $rows[0][9]);
        } finally {
            unlink($path);
        }
    }

    public function testRejectReasonHeaderDoesNotDuplicateAnInputColumn(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_reason_column_');
        self::assertNotFalse($path);
        try {
            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,'
                . 'reason,reject_reason';
            $row = 'invalid,A,B,C,student,2026-01-01T12:00:00,2026-12-01T12:00:00,'
                . 'active,2026-01-01T12:00:00,existing,other';
            file_put_contents($path, $header . "\n" . $row . "\n");
            $upload = new UploadedFile($path, 'reason.csv', 'text/csv', filesize($path));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => $upload]);
            $preview = $this->app()->handle($request);
            self::assertSame(201, $preview->getStatusCode());

            $response = $this->get('/api/imports/' . $this->json($preview)['id'] . '/rejects.csv');
            $rows = $this->csv((string) $response->getBody());
            self::assertSame(['reason', 'reject_reason', 'reject_reason_2'], array_slice($rows[0], -3));
            self::assertSame(['existing', 'other'], array_slice($rows[1], 9, 2));
            self::assertStringContainsString('invalid_email', $rows[1][11]);
        } finally {
            unlink($path);
        }
    }

    public function testRejectDownloadIncludesStaleAndDuplicateRows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_reasons_');
        self::assertNotFalse($path);
        $file = fopen($path, 'wb');
        self::assertNotFalse($file);
        try {
            $header = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at',
                'status', 'source_updated_at'];
            fputcsv($file, $header, ',', '"', '', "\n");
            foreach (['2026-01-02T13:00:00', '2026-01-02T13:00:00', '2026-01-01T13:00:00'] as $updated) {
                $row = ['same@example.com', 'First', 'Last', 'A', 'student', '2026-02-01T13:00:00',
                    '2026-11-01T13:00:00', 'active', $updated];
                fputcsv($file, $row, ',', '"', '', "\n");
            }
            fclose($file);
            $upload = new UploadedFile($path, 'duplicates.csv', 'text/csv', filesize($path));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => $upload]);
            $job = $this->json($this->app()->handle($request))['id'];
            $response = $this->get('/api/imports/' . $job . '/rejects.csv');
            self::assertSame(200, $response->getStatusCode());
            $rows = $this->csv((string) $response->getBody());
            self::assertCount(3, $rows);
            self::assertStringContainsString('Record 2: Duplicate in file (duplicate_in_file)', $rows[1][9]);
            self::assertStringContainsString('Record 3:', $rows[2][9]);
            self::assertStringContainsString('stale_source', $rows[2][9]);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            unlink($path);
        }
    }

    public function testRejectDownloadExplainsEqualTimestampDifference(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_equal_');
        self::assertNotFalse($path);
        try {
            $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
            $row = 'same@example.com,First,Last,A,%s,2026-02-01T13:00:00,2026-11-01T13:00:00,'
                . 'active,2026-01-02T13:00:00';
            file_put_contents($path, $header . "\n" . sprintf($row, 'student') . "\n");
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview');
            $student = new UploadedFile($path, 'equal.csv', 'text/csv');
            $first = $this->app()->handle($request->withUploadedFiles(['file' => $student]));
            self::assertSame(201, $first->getStatusCode());
            self::assertSame(200, $this->apply($this->json($first)['id'])->getStatusCode());

            file_put_contents($path, $header . "\n" . sprintf($row, 'teacher') . "\n");
            $teacher = new UploadedFile($path, 'equal.csv', 'text/csv');
            $second = $this->app()->handle($request->withUploadedFiles(['file' => $teacher]));
            self::assertSame(201, $second->getStatusCode());
            $job = $this->json($second)['id'];
            $response = $this->get('/api/imports/' . $job . '/rejects.csv');
            $rows = $this->csv((string) $response->getBody());
            self::assertStringContainsString('stale_source', $rows[1][9]);
            self::assertStringContainsString('equal', $rows[1][9]);
        } finally {
            unlink($path);
        }
    }

    public function testLargeRejectExportRemainsWithinMemoryLimit(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http_large_reject_');
        self::assertNotFalse($path);
        $file = fopen($path, 'wb');
        self::assertNotFalse($file);
        try {
            $header = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at',
                'ends_at', 'status', 'source_updated_at'];
            fputcsv($file, $header, ',', '"', '', "\n");
            for ($line = 1; $line <= 12; $line++) {
                $row = ['invalid-' . $line, str_repeat('N', 262144), 'Person', 'Course', 'student',
                    '2026-01-01T12:00:00', '2026-12-01T12:00:00', 'active', '2026-01-01T12:00:00'];
                fputcsv($file, $row, ',', '"', '', "\n");
            }
            fclose($file);
            $upload = new UploadedFile($path, 'large.csv', 'text/csv', filesize($path));
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
                ->withUploadedFiles(['file' => $upload]);
            $preview = $this->app()->handle($request);
            self::assertSame(201, $preview->getStatusCode());
            $job = $this->json($preview)['id'];
            $response = $this->get('/api/imports/' . $job . '/rejects.csv');
            self::assertSame(200, $response->getStatusCode());
            self::assertGreaterThan(2097152, $response->getBody()->getSize());
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            unlink($path);
        }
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
            self::assertSame('base64:' . base64_encode("\xFF"), $rows[1]['raw_fields']['first_name']);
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
            $rejects = file_get_contents($url . '/api/imports/' . $created['id'] . '/rejects.csv');
            self::assertNotFalse($rejects);
            self::assertCount(5, $this->csv($rejects));
            $applyContext = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/json',
                'content' => '{}',
                'timeout' => 30,
                'ignore_errors' => true,
            ]]);
            $applied = file_get_contents($url . '/api/imports/' . $created['id'] . '/apply', false, $applyContext);
            self::assertNotFalse($applied);
            self::assertStringContainsString('200', $http_response_header[0] ?? '');
            self::assertSame('applied', json_decode($applied, true, 512, JSON_THROW_ON_ERROR)['status']);
            self::assertSame(32, $this->tableCount('enrolments'));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private function samplePreview(): int
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $upload = new UploadedFile($sample, 'sample.csv', 'text/csv', filesize($sample));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/preview')
            ->withUploadedFiles(['file' => $upload]);
        $response = $this->app()->handle($request);
        self::assertSame(201, $response->getStatusCode());
        $id = $this->json($response)['id'];
        self::assertIsInt($id);
        return $id;
    }

    private function apply(int $id): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/imports/' . $id . '/apply')
            ->withHeader('Content-Type', 'application/json');
        return $this->app()->handle($request);
    }

    /** @return list<list<string|null>> */
    private function csv(string $content): array
    {
        $file = fopen('php://temp', 'w+b');
        self::assertIsResource($file);
        try {
            fwrite($file, $content);
            rewind($file);
            $rows = [];
            while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
                $rows[] = $row;
            }
            return $rows;
        } finally {
            fclose($file);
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
