<?php

declare(strict_types=1);

namespace App\Http;

use App\Apply\ApplyService;
use App\Apply\ApplyStatus;
use App\Apply\ImportJobNotFoundException;
use App\Apply\ImportNotApplicableException;
use Closure;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final readonly class ApplyController
{
    /** @param Closure(): PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    /** @param array<string, string> $args */
    public function apply(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $contentType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0]));
        if ($contentType !== 'application/json') {
            return JsonResponse::create(['error' => 'Content-Type must be application/json.'], 415);
        }
        $jobId = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($jobId === false) {
            return JsonResponse::create(['error' => 'Invalid import ID.'], 400);
        }
        $body = (string) $request->getBody();
        try {
            $decoded = $body === '' ? (object) [] : json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return JsonResponse::create(['error' => 'Invalid JSON request body.'], 400);
        }
        if (
            !is_object($decoded)
            || (property_exists($decoded, 'confirm_empty_snapshot') && !is_bool($decoded->confirm_empty_snapshot))
        ) {
            return JsonResponse::create(['error' => 'Invalid empty snapshot confirmation.'], 400);
        }
        $confirmEmpty = ($decoded->confirm_empty_snapshot ?? false) === true;
        try {
            $result = (new ApplyService(($this->connectionFactory)()))->apply($jobId, $confirmEmpty);
            if ($result->status === ApplyStatus::Outdated) {
                return JsonResponse::create([
                    'id' => $jobId,
                    'status' => 'outdated',
                    'error' => 'Preview is outdated; create a new preview.',
                ], 409);
            }
            return JsonResponse::create([
                'id' => $jobId,
                'status' => 'applied',
                'already_applied' => $result->status === ApplyStatus::AlreadyApplied,
                'revision' => $result->revision,
                'domain_changed' => $result->domainChanged,
                'removed' => $result->removed,
            ]);
        } catch (ImportJobNotFoundException) {
            return JsonResponse::create(['error' => 'Import not found.'], 404);
        } catch (ImportNotApplicableException $exception) {
            return JsonResponse::create(['error' => $exception->getMessage()], 409);
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not apply the import preview.'], 500);
        }
    }
}
