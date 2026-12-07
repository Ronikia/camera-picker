<?php

declare(strict_types=1);

// Фронт-контроллер. Для встроенного сервера PHP это ещё и router-скрипт:
//   php -S localhost:8000 -t public public/index.php

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (PHP_SAPI === 'cli-server') {
    // Существующие статические файлы (css/js/img) отдаёт сам сервер
    if ($path !== '/' && is_file(__DIR__ . $path)) {
        return false;
    }
    // Всё, что не API, — HTML-страница: камера, объектив или каталог
    if (!str_starts_with($path, '/api/')) {
        $page = match (true) {
            str_starts_with($path, '/cameras/') => 'camera.html',
            str_starts_with($path, '/lenses/')  => 'lens.html',
            default                             => 'index.html',
        };
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/' . $page);
        return true;
    }
}

require __DIR__ . '/../config/bootstrap.php';

use App\Controller\CameraController;
use App\Controller\LensController;
use App\Controller\UseCaseController;
use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Router;
use App\Repository\CameraRepository;
use App\Repository\LensRepository;
use App\Repository\UseCaseRepository;

$debug = filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOL);

try {
    $router = new Router();

    $router->get('/api/cameras', static fn (array $query): JsonResponse => (new CameraController(
        new CameraRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new LensRepository(Database::connection()),
    ))->index($query));

    $router->get('/api/cameras/facets', static fn (array $query): JsonResponse => (new CameraController(
        new CameraRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new LensRepository(Database::connection()),
    ))->facets($query));

    $router->get('/api/cameras/{brand}/{slug}', static fn (array $query, array $params): JsonResponse => (new CameraController(
        new CameraRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new LensRepository(Database::connection()),
    ))->show($query, $params));

    $router->get('/api/cameras/compare', static fn (array $query): JsonResponse => (new CameraController(
        new CameraRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new LensRepository(Database::connection()),
    ))->compare($query));

    $router->get('/api/lenses', static fn (array $query): JsonResponse => (new LensController(
        new LensRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new CameraRepository(Database::connection()),
    ))->index($query));

    $router->get('/api/lenses/facets', static fn (array $query): JsonResponse => (new LensController(
        new LensRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new CameraRepository(Database::connection()),
    ))->facets($query));

    $router->get('/api/lenses/{brand}/{mount}/{slug}', static fn (array $query, array $params): JsonResponse => (new LensController(
        new LensRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new CameraRepository(Database::connection()),
    ))->show($query, $params));

    $router->get('/api/lenses/compare', static fn (array $query): JsonResponse => (new LensController(
        new LensRepository(Database::connection()),
        new UseCaseRepository(Database::connection()),
        new CameraRepository(Database::connection()),
    ))->compare($query));

    $router->get('/api/use-cases',static fn (): JsonResponse =>
        (new UseCaseController(new UseCaseRepository(Database::connection())))->index());

    $response = $router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET);
} catch (HttpException $e) {
    $response = JsonResponse::error($e->status, $e->getMessage());
} catch (Throwable $e) {
    // Детали ошибки — только в лог (и в ответ при APP_DEBUG), клиенту — общий текст
    error_log((string) $e);
    $response = JsonResponse::error(500, $debug ? $e->getMessage() : 'Internal server error');
}

$response->send();
