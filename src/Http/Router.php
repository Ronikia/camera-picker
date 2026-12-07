<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Минимальный роутер: метод + путь. Шаблон может содержать сегменты {name} (имя [a-z_]+):
 * /api/cameras/{brand}/{slug}. Сегмент совпадает ровно с одним непустым куском пути.
 * Статический маршрут приоритетнее шаблонного независимо от порядка регистрации.
 * Значения сегментов отдаются обработчику как есть — валидирует контроллер.
 */
final class Router
{
    /** @var array<string, array<string, callable>> метод => шаблон => обработчик */
    private array $routes = [];

    /**
     * @param callable(array<string, mixed>, array<string, string>): JsonResponse $handler
     *        получает query-параметры и значения сегментов пути (у статических маршрутов — [])
     */
    public function get(string $pattern, callable $handler): void
    {
        $this->routes['GET'][$pattern] = $handler;
    }

    /**
     * @param array<string, mixed> $query
     */
    public function dispatch(string $method, string $path, array $query): JsonResponse
    {
        $path = rtrim($path, '/') ?: '/';

        $match = $this->find($this->routes[$method] ?? [], $path);
        if ($match !== null) {
            [$handler, $params] = $match;

            return $handler($query, $params);
        }

        foreach ($this->routes as $routeMethod => $routes) {
            if ($routeMethod !== $method && $this->find($routes, $path) !== null) {
                return JsonResponse::error(405, 'Method not allowed');
            }
        }

        return JsonResponse::error(404, 'Not found');
    }

    /**
     * @param array<string, callable> $routes шаблон => обработчик
     * @return array{0: callable, 1: array<string, string>}|null
     */
    private function find(array $routes, string $path): ?array
    {
        if (isset($routes[$path])) {
            return [$routes[$path], []];
        }

        $segments = explode('/', $path);
        foreach ($routes as $pattern => $handler) {
            $patternSegments = explode('/', $pattern);
            if (count($patternSegments) !== count($segments)) {
                continue;
            }

            $params = [];
            foreach ($patternSegments as $i => $part) {
                if (preg_match('/^\{([a-z_]+)\}$/', $part, $m) === 1) {
                    if ($segments[$i] === '') {
                        continue 2;
                    }
                    $params[$m[1]] = $segments[$i];
                } elseif ($part !== $segments[$i]) {
                    continue 2;
                }
            }

            return [$handler, $params];
        }

        return null;
    }
}
