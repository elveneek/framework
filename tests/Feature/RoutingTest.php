<?php

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require_once dirname(__DIR__, 2) . '/core/core.php';
require_once dirname(__DIR__, 2) . '/core/ResponseException.php';
require_once dirname(__DIR__, 2) . '/core/view/View.php';

beforeEach(function () {
    // Limit this fixture to dispatch. No project discovery, middleware files or database.
    $this->router = new class extends ElveneekCore {
        public function __construct()
        {
            self::$instance = $this;
            $this->container = new DI\Container();
            $this->currentIncludedFilename = __FILE__;
            $this->dynamicRoutes = ['GET' => [], 'POST' => []];
            $this->middlewaresCollection = [$this];
        }
    };
});

afterEach(function () {
    ElveneekCore::$instance = false;
    View::$routesPaths = [];
});

it('selects the callback by HTTP method and passes PSR-7 arguments after the captures', function () {
    $this->router->get('/items/:id', fn ($id) => "get $id");
    $this->router->post('/items/:id', function (string $id, ServerRequestInterface $request, ResponseInterface $response) {
        $response->getBody()->write($request->getMethod() . " $id");
        return $response->withStatus(201);
    });
    $this->router->prepareAndCompileRoutes();

    $get = $this->router->dispachAll(new ServerRequest('GET', '/items/4?draft=1'));
    $post = $this->router->dispachAll(new ServerRequest('POST', '/items/5'));

    expect((string) $get->getBody())->toBe('get 4')
        ->and($post->getStatusCode())->toBe(201)
        ->and((string) $post->getBody())->toBe('POST 5');
});

it('keeps both dynamic routes when they share the only prefix', function () {
    $this->router->get('/catalog/:slug/edit', fn ($slug) => $slug);
    $this->router->get('/catalog/:slug/edit/:id', fn ($slug, $id) => "$slug-$id");
    $this->router->prepareAndCompileRoutes();

    $add = $this->router->dispachAll(new ServerRequest('GET', '/catalog/products/edit'));
    $edit = $this->router->dispachAll(new ServerRequest('GET', '/catalog/photos/edit/5'));
    expect((string) $add->getBody())->toBe('products')
        ->and((string) $edit->getBody())->toBe('photos-5');
});

it('prioritizes static routes and passes the original HEAD method to the GET handler', function () {
    $this->router->get('/items/:id', fn () => 'dynamic');
    $this->router->get('/items/new', fn (ServerRequestInterface $request) => $request->getMethod());
    $this->router->prepareAndCompileRoutes();

    $response = $this->router->dispachAll(new ServerRequest('HEAD', '/items/new'));
    expect((string) $response->getBody())->toBe('HEAD');
});

it('returns 404 without a dynamic route or a matching HTTP method', function ($method) {
    $this->router->prepareAndCompileRoutes();

    $response = $this->router->dispachAll(new ServerRequest($method, '/missing'));
    expect($response->getStatusCode())->toBe(404);
})->with(['GET', 'POST', 'DELETE']);

it('restores request state and output buffering between dispatches', function () {
    $this->router->get('/fail', function () {
        d()->message = 'previous request';
        echo 'partial output';
        throw new RuntimeException('Request failed');
    });
    $this->router->get('/next', function () {
        echo d()->message ?: 'clean';
    });
    $this->router->prepareAndCompileRoutes();

    $level = ob_get_level();
    expect(fn () => $this->router->dispachAll(new ServerRequest('GET', '/fail')))
        ->toThrow(RuntimeException::class, 'Request failed');
    expect(ob_get_level())->toBe($level);
    $response = $this->router->dispachAll(new ServerRequest('GET', '/next'));
    expect((string) $response->getBody())->toBe('clean');
});

it('discards buffered output when a route throws a response', function () {
    $this->router->get('/early', function () {
        echo 'discarded';
        throw new ResponseException(new Response(303, ['Location' => '/']));
    });
    $this->router->prepareAndCompileRoutes();

    $level = ob_get_level();
    $response = $this->router->dispachAll(new ServerRequest('GET', '/early'));
    expect($response->getStatusCode())->toBe(303)
        ->and($response->getHeaderLine('Location'))->toBe('/')
        ->and((string) $response->getBody())->toBe('')
        ->and(ob_get_level())->toBe($level);
});
