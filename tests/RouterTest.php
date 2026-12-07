<?php

declare(strict_types=1);

namespace Tests;

use App\Http\JsonResponse;
use App\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    /**
     * Обработчик, который возвращает своё имя и всё, что получил.
     */
    private static function echo(string $name): callable
    {
        return static fn (array $query, array $params): JsonResponse => new JsonResponse([
            'handler' => $name,
            'query' => $query,
            'params' => $params,
        ]);
    }

    public function testStaticRouteGetsEmptyParams(): void
    {
        $router = new Router();
        $router->get('/api/cameras', self::echo('list'));

        $response = $router->dispatch('GET', '/api/cameras', []);

        self::assertSame(200, $response->status);
        self::assertSame('list', $response->payload['handler']);
        self::assertSame([], $response->payload['params']);
    }

    public function testPatternWithOneParam(): void
    {
        $router = new Router();
        $router->get('/api/brands/{slug}', self::echo('brand'));

        $response = $router->dispatch('GET', '/api/brands/sony', []);

        self::assertSame(200, $response->status);
        self::assertSame('brand', $response->payload['handler']);
        self::assertSame(['slug' => 'sony'], $response->payload['params']);
    }

    public function testPatternWithTwoParams(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        $response = $router->dispatch('GET', '/api/cameras/sony/a7-iv', []);

        self::assertSame(200, $response->status);
        self::assertSame(['brand' => 'sony', 'slug' => 'a7-iv'], $response->payload['params']);
    }

    public function testPatternWithThreeParams(): void
    {
        $router = new Router();
        $router->get('/api/lenses/{brand}/{mount}/{slug}', self::echo('lens'));

        $response = $router->dispatch('GET', '/api/lenses/sigma/sony_e/35-f1-4-dg-dn-art', []);

        self::assertSame(200, $response->status);
        self::assertSame(
            ['brand' => 'sigma', 'mount' => 'sony_e', 'slug' => '35-f1-4-dg-dn-art'],
            $response->payload['params'],
        );
    }

    public function testParamNamesWithUnderscore(): void
    {
        $router = new Router();
        $router->get('/api/x/{use_case}', self::echo('x'));

        $response = $router->dispatch('GET', '/api/x/portrait', []);

        self::assertSame(['use_case' => 'portrait'], $response->payload['params']);
    }

    public function testParamValuesAreRawNotDecoded(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        $response = $router->dispatch('GET', '/api/cameras/So%20ny/A7.IV', []);

        self::assertSame(200, $response->status);
        self::assertSame(['brand' => 'So%20ny', 'slug' => 'A7.IV'], $response->payload['params']);
    }

    public function testQueryIsPassedToPatternHandler(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        $query = ['use_case' => 'portrait', 'limit' => '10'];
        $response = $router->dispatch('GET', '/api/cameras/sony/a7-iv', $query);

        self::assertSame($query, $response->payload['query']);
    }

    public function testQueryIsPassedToStaticHandler(): void
    {
        $router = new Router();
        $router->get('/api/cameras', self::echo('list'));

        $query = ['brand' => 'canon'];
        $response = $router->dispatch('GET', '/api/cameras', $query);

        self::assertSame($query, $response->payload['query']);
    }

    public function testFewerSegmentsIs404(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        self::assertSame(404, $router->dispatch('GET', '/api/cameras/sony', [])->status);
    }

    public function testMoreSegmentsIs404(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        self::assertSame(404, $router->dispatch('GET', '/api/cameras/sony/a7-iv/extra', [])->status);
    }

    public function testEmptySegmentIs404(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        self::assertSame(404, $router->dispatch('GET', '/api/cameras//a7', [])->status);
    }

    public function testStaticLiteralSegmentsMustMatch(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        self::assertSame(404, $router->dispatch('GET', '/api/lenses/sony/a7-iv', [])->status);
    }

    public function testStaticRouteWinsWhenRegisteredAfterPattern(): void
    {
        $router = new Router();
        $router->get('/api/x/{id}', self::echo('pattern'));
        $router->get('/api/x/new', self::echo('static'));

        $static = $router->dispatch('GET', '/api/x/new', []);
        self::assertSame('static', $static->payload['handler']);
        self::assertSame([], $static->payload['params']);

        $pattern = $router->dispatch('GET', '/api/x/42', []);
        self::assertSame('pattern', $pattern->payload['handler']);
        self::assertSame(['id' => '42'], $pattern->payload['params']);
    }

    public function testStaticRouteWinsWhenRegisteredBeforePattern(): void
    {
        $router = new Router();
        $router->get('/api/x/new', self::echo('static'));
        $router->get('/api/x/{id}', self::echo('pattern'));

        self::assertSame('static', $router->dispatch('GET', '/api/x/new', [])->payload['handler']);

        $pattern = $router->dispatch('GET', '/api/x/42', []);
        self::assertSame('pattern', $pattern->payload['handler']);
        self::assertSame(['id' => '42'], $pattern->payload['params']);
    }

    public function testTrailingSlashIsIgnoredForPattern(): void
    {
        $router = new Router();
        $router->get('/api/x/{id}', self::echo('pattern'));

        $response = $router->dispatch('GET', '/api/x/42/', []);

        self::assertSame(200, $response->status);
        self::assertSame(['id' => '42'], $response->payload['params']);
    }

    public function testTrailingSlashIsIgnoredForStatic(): void
    {
        $router = new Router();
        $router->get('/api/cameras', self::echo('list'));

        self::assertSame('list', $router->dispatch('GET', '/api/cameras/', [])->payload['handler']);
    }

    public function testRootStaysRoot(): void
    {
        $router = new Router();
        $router->get('/', self::echo('root'));

        $response = $router->dispatch('GET', '/', []);

        self::assertSame(200, $response->status);
        self::assertSame('root', $response->payload['handler']);
        self::assertSame([], $response->payload['params']);
    }

    public function testWrongMethodOnPatternIs405(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        $response = $router->dispatch('POST', '/api/cameras/sony/a7-iv', []);

        self::assertSame(405, $response->status);
        self::assertSame(405, $response->payload['error']['status']);
    }

    public function testWrongMethodOnStaticIs405(): void
    {
        $router = new Router();
        $router->get('/api/cameras', self::echo('list'));

        self::assertSame(405, $router->dispatch('POST', '/api/cameras', [])->status);
    }

    public function testWrongMethodAndUnknownPathIs404(): void
    {
        $router = new Router();
        $router->get('/api/cameras/{brand}/{slug}', self::echo('camera'));

        self::assertSame(404, $router->dispatch('POST', '/api/cameras/sony', [])->status);
    }

    public function testUnknownPathIs404(): void
    {
        $router = new Router();
        $router->get('/api/cameras', self::echo('list'));

        $response = $router->dispatch('GET', '/api/nothing', []);

        self::assertSame(404, $response->status);
        self::assertSame(404, $response->payload['error']['status']);
    }

    public function testEmptyRouterIs404(): void
    {
        self::assertSame(404, (new Router())->dispatch('GET', '/api/cameras', [])->status);
    }

    public function testHandlerWithSingleArgumentWorksForStatic(): void
    {
        $router = new Router();
        $router->get('/api/cameras', static fn (array $query): JsonResponse => new JsonResponse(['q' => $query]));

        $response = $router->dispatch('GET', '/api/cameras', ['a' => '1']);

        self::assertSame(200, $response->status);
        self::assertSame(['q' => ['a' => '1']], $response->payload);
    }

    public function testHandlerWithSingleArgumentWorksForPattern(): void
    {
        $router = new Router();
        $router->get('/api/x/{id}', static fn (array $query): JsonResponse => new JsonResponse(['q' => $query]));

        $response = $router->dispatch('GET', '/api/x/42', ['a' => '1']);

        self::assertSame(200, $response->status);
        self::assertSame(['q' => ['a' => '1']], $response->payload);
    }

    public function testPatternsWithDifferentSegmentCountDoNotConflict(): void
    {
        $router = new Router();
        $router->get('/api/lenses/{brand}/{mount}/{slug}', self::echo('lens'));
        $router->get('/api/lenses/compare', self::echo('compare'));
        $router->get('/api/lenses/{brand}', self::echo('brand'));

        $compare = $router->dispatch('GET', '/api/lenses/compare', ['ids' => '1,2']);
        self::assertSame('compare', $compare->payload['handler']);
        self::assertSame([], $compare->payload['params']);
        self::assertSame(['ids' => '1,2'], $compare->payload['query']);

        $lens = $router->dispatch('GET', '/api/lenses/sony/sony_e/fe-50-f1-8', []);
        self::assertSame('lens', $lens->payload['handler']);
        self::assertSame(
            ['brand' => 'sony', 'mount' => 'sony_e', 'slug' => 'fe-50-f1-8'],
            $lens->payload['params'],
        );

        $brand = $router->dispatch('GET', '/api/lenses/sigma', []);
        self::assertSame('brand', $brand->payload['handler']);
        self::assertSame(['brand' => 'sigma'], $brand->payload['params']);

        self::assertSame(404, $router->dispatch('GET', '/api/lenses/sony/sony_e', [])->status);
    }
}
