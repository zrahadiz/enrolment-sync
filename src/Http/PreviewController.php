<?php

declare(strict_types=1);

namespace App\Http;

use App\Csv\CsvReadException;
use App\Import\ImportException;
use App\Import\ImportRunner;
use Closure;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Throwable;

final readonly class PreviewController
{
    /** @param Closure(): PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $length = $request->getHeaderLine('Content-Length');
        $normalLength = ltrim($length, '0');
        if (ctype_digit($length) && (strlen($normalLength) > 9 || (int) $normalLength > 115343360)) {
            return JsonResponse::create(['error' => 'Uploaded request exceeds the size limit.'], 413);
        }
        $upload = $request->getUploadedFiles()['file'] ?? null;
        if (!$upload instanceof UploadedFileInterface) {
            return JsonResponse::create(['error' => 'A CSV file is required.'], 400);
        }
        try {
            $service = new UploadPreviewService(fn (): ImportRunner => new ImportRunner(($this->connectionFactory)()));
            $id = $service->preview($upload);
            return JsonResponse::create(['id' => $id, 'status' => 'previewed'], 201);
        } catch (UploadException $exception) {
            return JsonResponse::create(['error' => $exception->getMessage()], $exception->getCode());
        } catch (CsvReadException | ImportException $exception) {
            return JsonResponse::create(['error' => $exception->getMessage()], 422);
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not create the import preview.'], 500);
        }
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $jobId = $this->positiveInt($args['id'] ?? null, PHP_INT_MAX);
        if ($jobId === null) {
            return JsonResponse::create(['error' => 'Invalid import ID.'], 400);
        }
        try {
            $result = (new PreviewRepository(($this->connectionFactory)()))->summary($jobId);
            return $result === null
                ? JsonResponse::create(['error' => 'Import not found.'], 404)
                : JsonResponse::create($result);
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not read the import preview.'], 500);
        }
    }

    /** @param array<string, string> $args */
    public function rows(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $jobId = $this->positiveInt($args['id'] ?? null, PHP_INT_MAX);
        $query = $request->getQueryParams();
        $page = $this->positiveInt($query['page'] ?? '1', 1000000);
        $limit = $this->positiveInt($query['limit'] ?? '50', 100);
        $action = $query['action'] ?? null;
        $group = $query['group'] ?? null;
        if (
            $jobId === null || $page === null || $limit === null
            || ($action !== null && (!is_string($action)
                || !in_array($action, ['create', 'update', 'unchanged', 'skip', 'conflict'], true)))
            || ($group !== null && (!is_string($group) || !in_array($group, ['accepted', 'rejected'], true)))
        ) {
            return JsonResponse::create(['error' => 'Invalid pagination or action filter.'], 400);
        }
        try {
            $repository = new PreviewRepository(($this->connectionFactory)());
            if (!$repository->exists($jobId)) {
                return JsonResponse::create(['error' => 'Import not found.'], 404);
            }
            $total = $repository->countRows($jobId, $action, $group);
            $result = (new ResponseFactory())->createResponse()->withHeader('Content-Type', 'application/json');
            $body = $result->getBody();
            $body->write(sprintf('{"id":%d,"page":%d,"limit":%d,"total":%d,"rows":[', $jobId, $page, $limit, $total));
            $first = true;
            foreach ($repository->rows($jobId, $action, $page, $limit, $group) as $row) {
                $body->write(($first ? '' : ',') . json_encode($row, JSON_THROW_ON_ERROR));
                $first = false;
            }
            $body->write(']}');
            return $result;
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not read preview rows.'], 500);
        }
    }

    /** @param array<string, string> $args */
    public function removals(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $id = $this->positiveInt($args['id'] ?? null, PHP_INT_MAX);
        $query = $request->getQueryParams();
        $page = $this->positiveInt($query['page'] ?? '1', 1000000);
        $limit = $this->positiveInt($query['limit'] ?? '10', 10);
        if ($id === null || $page === null || $limit === null) {
            return JsonResponse::create(['error' => 'Invalid import ID or pagination.'], 400);
        }
        try {
            $repository = new PreviewRepository(($this->connectionFactory)());
            if (!$repository->exists($id)) {
                return JsonResponse::create(['error' => 'Import not found.'], 404);
            }
            return JsonResponse::create($repository->removals($id, $page, $limit));
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not read removal preview.'], 500);
        }
    }

    private function positiveInt(mixed $value, int $maximum): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
        return $result === false ? null : $result;
    }
}
