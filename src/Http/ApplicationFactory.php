<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;

final class ApplicationFactory
{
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

        return $app;
    }
}
