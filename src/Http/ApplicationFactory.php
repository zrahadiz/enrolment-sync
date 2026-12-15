<?php

declare(strict_types=1);

namespace App\Http;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use Closure;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;

final class ApplicationFactory
{
    /** @param ?Closure(): PDO $connectionFactory */
    public function __construct(private readonly ?Closure $connectionFactory = null)
    {
    }

    /** @return App<null> */
    public function create(): App
    {
        $app = new App(new ResponseFactory());
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);

        $app->get('/api/health', static function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ): ResponseInterface {
            $response->getBody()->write('{"status":"ok"}');
            return $response->withHeader('Content-Type', 'application/json');
        });

        $factory = $this->connectionFactory ?? static fn (): PDO =>
            (new ConnectionFactory(DatabaseConfig::fromEnvironment()))->create();
        $previews = new PreviewController($factory);
        $app->post('/api/imports/preview', [$previews, 'create']);
        $app->get('/api/imports/{id:[0-9]+}', [$previews, 'show']);
        $app->get('/api/imports/{id:[0-9]+}/rows', [$previews, 'rows']);
        $conflicts = new ConflictController($factory);
        $app->get('/api/imports/{id:[0-9]+}/conflicts/next', [$conflicts, 'next']);
        $app->post('/api/imports/{id:[0-9]+}/conflicts', [$conflicts, 'resolve']);
        $app->post('/api/imports/{id:[0-9]+}/apply', [new ApplyController($factory), 'apply']);
        $app->get('/api/imports/{id:[0-9]+}/rejects.csv', [new RejectController($factory), 'download']);

        return $app;
    }
}
