<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\ApplicationFactory;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class HttpApplicationTest extends TestCase
{
    public function testHealthEndpointReturnsJson(): void
    {
        $app = (new ApplicationFactory())->create();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/health');
        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['status' => 'ok'],
            json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testUnknownRouteReturnsNotFound(): void
    {
        $app = (new ApplicationFactory())->create();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/not-found');
        self::assertSame(404, $app->handle($request)->getStatusCode());
    }

    public function testHealthDoesNotAcceptPost(): void
    {
        $app = (new ApplicationFactory())->create();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/health');
        self::assertSame(405, $app->handle($request)->getStatusCode());
    }
}
