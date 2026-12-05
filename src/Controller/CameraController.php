<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Repository\CameraRepository;
use App\Repository\UseCaseRepository;

final class CameraController
{
    private const SLUG_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';
    private const MAX_LIMIT = 100;
    private const MAX_LIST_ITEMS = 20;
    private const MAX_PRICE = 1_000_000;

    public function __construct(
        private readonly CameraRepository $cameras,
        private readonly UseCaseRepository $useCases,
    ) {
    }

    /**
     * GET /api/cameras?use_case=portrait&mount=sony-e,canon-rf&sensor=full_frame,aps_c&type=mirrorless
     *                 &price_min=800&price_max=2500&limit=20&offset=0
     *
     * @param array<string, mixed> $query
     */
    public function index(array $query): JsonResponse
    {
        $filters = $this->filters($query);
        $limit = $this->intParam($query, 'limit', 50, 1, self::MAX_LIMIT);
        $offset = $this->intParam($query, 'offset', 0, 0, PHP_INT_MAX);

        $result = $this->cameras->search($filters, $limit, $offset);

        return new JsonResponse([
            'data' => $result['items'],
            'meta' => ['total' => $result['total'], 'limit' => $limit, 'offset' => $offset],
        ]);
    }

    /**
     * GET /api/cameras/facets — счётчики для панели фильтров (те же параметры фильтров, что у index).
     *
     * @param array<string, mixed> $query
     */
    public function facets(array $query): JsonResponse
    {
        return new JsonResponse(['data' => $this->cameras->facets($this->filters($query))]);
    }

    /**
     * Разбор и валидация фильтров из query string.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function filters(array $query): array
    {
        $filters = [];

        if (($brand = $this->stringParam($query, 'brand')) !== null) {
            $filters['brand'] = $this->slug($brand, 'brand');
        }

        if (($useCase = $this->stringParam($query, 'use_case')) !== null) {
            $filters['use_case'] = $this->slug($useCase, 'use_case');
            if (!$this->useCases->exists($filters['use_case'])) {
                throw new HttpException(400, "Unknown use case \"{$filters['use_case']}\"");
            }
        }

        $mounts = $this->listParam($query, 'mount');
        foreach ($mounts as $mount) {
            $this->slug($mount, 'mount');
        }
        if ($mounts !== []) {
            $filters['mounts'] = $mounts;
        }

        $types = $this->listParam($query, 'type');
        foreach ($types as $type) {
            $this->oneOf($type, array_keys(CameraRepository::BODY_TYPE_NAMES), 'type');
        }
        if ($types !== []) {
            $filters['types'] = $types;
        }

        $sensors = [];
        foreach ($this->listParam($query, 'sensor') as $sensor) {
            // aps_c_canon — часть группы aps_c (старое значение фильтра)
            $sensor = $sensor === 'aps_c_canon' ? 'aps_c' : $sensor;
            $sensors[] = $this->oneOf($sensor, array_keys(CameraRepository::SENSOR_GROUPS), 'sensor');
        }
        if ($sensors !== []) {
            $filters['sensors'] = array_values(array_unique($sensors));
        }

        $priceMin = $this->optionalIntParam($query, 'price_min', 0, self::MAX_PRICE);
        $priceMax = $this->optionalIntParam($query, 'price_max', 0, self::MAX_PRICE);
        if ($priceMin !== null && $priceMax !== null && $priceMin > $priceMax) {
            throw new HttpException(400, 'Parameter "price_min" must not be greater than "price_max"');
        }
        if ($priceMin !== null) {
            $filters['price_min'] = $priceMin;
        }
        if ($priceMax !== null) {
            $filters['price_max'] = $priceMax;
        }

        return $filters;
    }

    // ------------------------------------------------------------------ валидация параметров

    /**
     * @param array<string, mixed> $query
     */
    private function stringParam(array $query, string $name): ?string
    {
        if (!isset($query[$name]) || $query[$name] === '') {
            return null;
        }
        // ?brand[]=x даёт массив — отвергаем
        if (!is_string($query[$name])) {
            throw new HttpException(400, "Parameter \"{$name}\" must be a string");
        }

        return $query[$name];
    }

    /**
     * Список через запятую: "sony-e,canon-rf" → ["sony-e", "canon-rf"] (пустые и повторы убираются).
     *
     * @param array<string, mixed> $query
     * @return list<string>
     */
    private function listParam(array $query, string $name): array
    {
        $raw = $this->stringParam($query, $name);
        if ($raw === null) {
            return [];
        }

        $items = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), 'strlen')));
        if (count($items) > self::MAX_LIST_ITEMS) {
            throw new HttpException(400, "Parameter \"{$name}\" accepts at most " . self::MAX_LIST_ITEMS . ' values');
        }

        return $items;
    }

    private function slug(string $value, string $name): string
    {
        if (strlen($value) > 128 || !preg_match(self::SLUG_PATTERN, $value)) {
            throw new HttpException(400, "Parameter \"{$name}\" must be a slug (a-z, 0-9, -)");
        }

        return $value;
    }

    /**
     * @param list<string> $allowed
     */
    private function oneOf(string $value, array $allowed, string $name): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new HttpException(400, "Parameter \"{$name}\" must be one of: " . implode(', ', $allowed));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function intParam(array $query, string $name, int $default, int $min, int $max): int
    {
        return $this->optionalIntParam($query, $name, $min, $max) ?? $default;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function optionalIntParam(array $query, string $name, int $min, int $max): ?int
    {
        $raw = $this->stringParam($query, $name);
        if ($raw === null) {
            return null;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) {
            throw new HttpException(400, "Parameter \"{$name}\" must be an integer between {$min} and {$max}");
        }

        return $value;
    }
}
