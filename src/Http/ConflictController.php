<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\ConflictResolutionException;
use App\Import\ConflictResolutionService;
use Closure;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final readonly class ConflictController
{
    /** @param Closure(): PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    /** @param array<string, string> $args */
    public function next(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = $this->positive($args['id'] ?? null);
        $page = $this->positive($request->getQueryParams()['page'] ?? '1');
        if ($id === null || $page === null || $page > 1000000) {
            return JsonResponse::create(['error' => 'Invalid import ID or page.'], 400);
        }
        try {
            $connection = ($this->connectionFactory)();
            if (!(new PreviewRepository($connection))->exists($id)) {
                return JsonResponse::create(['error' => 'Import not found.'], 404);
            }
            $conflict = (new ConflictResolutionService($connection))->next($id, $page);
            return JsonResponse::create(['conflict' => $conflict]);
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not read conflicts.'], 500);
        }
    }

    /** @param array<string, string> $args */
    public function resolve(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $id = $this->positive($args['id'] ?? null);
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0])) !== 'application/json') {
            return JsonResponse::create(['error' => 'Content-Type must be application/json.'], 415);
        }
        $body = json_decode((string) $request->getBody(), true);
        $group = is_array($body) ? $this->positive($body['group_line'] ?? null) : null;
        $selected = is_array($body) ? $this->positive($body['selected_line'] ?? null) : null;
        if ($id === null || $group === null || $selected === null) {
            return JsonResponse::create(['error' => 'Choose a valid conflict and row.'], 400);
        }
        try {
            $remaining = (new ConflictResolutionService(($this->connectionFactory)()))->resolve($id, $group, $selected);
            return JsonResponse::create(['remaining' => $remaining]);
        } catch (ConflictResolutionException $exception) {
            return JsonResponse::create(['error' => $exception->getMessage()], $exception->getCode());
        } catch (Throwable) {
            return JsonResponse::create(['error' => 'Could not resolve the conflict.'], 500);
        }
    }

    private function positive(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $number === false ? null : $number;
    }
}
