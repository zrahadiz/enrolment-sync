<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Throwable;

final readonly class RejectController
{
    /** @param Closure(): PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    /** @param array<string, string> $args */
    public function download(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $jobId = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($jobId === false) {
            return JsonResponse::create(['error' => 'Invalid import ID.'], 400);
        }
        try {
            $connection = ($this->connectionFactory)();
            if (!(new PreviewRepository($connection))->exists($jobId)) {
                return JsonResponse::create(['error' => 'Import not found.'], 404);
            }
            $result = (new ResponseFactory())->createResponse()
                ->withHeader('Content-Type', 'text/csv; charset=utf-8')
                ->withHeader('Content-Disposition', 'attachment; filename="rejects.csv"')
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('X-Content-Type-Options', 'nosniff');
            (new RejectCsvExporter($connection))->write($jobId, $result->getBody());
            return $result;
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not export rejected rows.'], 500);
        }
    }
}
