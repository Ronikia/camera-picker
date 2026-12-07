<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\QueryParams;
use App\Repository\CameraRepository;
use App\Repository\LensRepository;
use App\Repository\UseCaseRepository;

final class CameraController
{
    private const MAX_LIMIT = 100;
    private const MAX_PRICE = 1_000_000;
    public const MAX_COMPARE = 4;

    /**
     * Строки таблицы сравнения: поле камеры, подпись, единица, какое значение лучше
     * (higher | lower | null — не сравнивается). Для да/нет «higher» значит «да лучше».
     */
    private const COMPARE_ROWS = [
        ['key' => 'sensor_format',        'label' => 'Матрица',              'unit' => null,   'better' => null],
        ['key' => 'megapixels',           'label' => 'Разрешение',           'unit' => 'Мп',   'better' => 'higher'],
        ['key' => 'mount',                'label' => 'Байонет',              'unit' => null,   'better' => null],
        ['key' => 'burst_fps',            'label' => 'Серия',                'unit' => 'к/с',  'better' => 'higher'],
        ['key' => 'iso_max',              'label' => 'Макс. ISO',            'unit' => null,   'better' => 'higher'],
        ['key' => 'video_max_resolution', 'label' => 'Видео',                'unit' => null,   'better' => null],
        ['key' => 'ibis',                 'label' => 'Стабилизация матрицы', 'unit' => null,   'better' => 'higher'],
        ['key' => 'weather_sealed',       'label' => 'Защита от погоды',     'unit' => null,   'better' => 'higher'],
        ['key' => 'weight_g',             'label' => 'Вес',                  'unit' => 'г',    'better' => 'lower'],
        ['key' => 'price_usd',            'label' => 'Цена',                 'unit' => '$',    'better' => 'lower'],
        ['key' => 'release_year',         'label' => 'Год',                  'unit' => null,   'better' => null],
    ];

    public function __construct(
        private readonly CameraRepository $cameras,
        private readonly UseCaseRepository $useCases,
        private readonly LensRepository $lenses,
    ) {
    }

    /**
     * GET /api/cameras?use_case=portrait&mount=sony-e,canon-rf&sensor=full_frame,aps_c&type=mirrorless
     *                 &price_min=800&price_max=2500&lens=sony:sony-e:fe-85-f1-8&limit=20&offset=0
     *
     * С lens у каждой камеры есть поле compatibility (без lens поля нет).
     *
     * @param array<string, mixed> $query
     */
    public function index(array $query): JsonResponse
    {
        $params = new QueryParams($query);
        $filters = $this->filters($params);
        $limit = $params->int('limit', 50, 1, self::MAX_LIMIT);
        $offset = $params->int('offset', 0, 0, PHP_INT_MAX);

        $result = $this->cameras->search($filters, $limit, $offset);

        return new JsonResponse([
            'data' => $result['items'],
            'meta' => ['total' => $result['total'], 'limit' => $limit, 'offset' => $offset],
        ]);
    }

    /**
     * GET /api/cameras/{brand}/{slug} — полная карточка камеры.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $params сегменты пути
     */
    public function show(array $query, array $params): JsonResponse
    {
        $brand = QueryParams::checkSlug($params['brand'] ?? '', 'brand');
        $slug = QueryParams::checkSlug($params['slug'] ?? '', 'slug');

        $camera = $this->cameras->findDetail($brand, $slug)
            ?? throw new HttpException(404, 'Camera not found');

        return new JsonResponse(['data' => $camera]);
    }

    /**
     * GET /api/cameras/facets — счётчики для панели фильтров (те же параметры фильтров, что у index).
     *
     * @param array<string, mixed> $query
     */
    public function facets(array $query): JsonResponse
    {
        return new JsonResponse(['data' => $this->cameras->facets($this->filters(new QueryParams($query)))]);
    }

    /**
     * GET /api/cameras/compare?items=sony:a7-iv,nikon:z6-iii — до MAX_COMPARE камер в порядке items,
     * у каждой matches: { use_case slug: 0..100 }. В meta — строки таблицы и список сценариев.
     *
     * @param array<string, mixed> $query
     */
    public function compare(array $query): JsonResponse
    {
        $params = new QueryParams($query);
        $items = $params->list('items');
        if ($items === []) {
            throw new HttpException(400, 'Parameter "items" is required');
        }
        if (count($items) > self::MAX_COMPARE) {
            throw new HttpException(400, 'At most ' . self::MAX_COMPARE . ' cameras can be compared');
        }

        $keys = array_map(static fn (string $item): array => QueryParams::checkCameraKey($item, 'items'), $items);
        $cameras = $this->cameras->findForComparison($keys);

        if (count($cameras) !== count($keys)) {
            $found = array_map(static fn (array $c): string => "{$c['brand']['slug']}:{$c['slug']}", $cameras);
            $missing = array_values(array_diff($items, $found));
            throw new HttpException(400, "Unknown camera \"{$missing[0]}\"");
        }

        $useCases = array_map(
            static fn (array $u): array => ['slug' => $u['slug'], 'name' => $u['name']],
            $this->useCases->all(),
        );

        return new JsonResponse([
            'data' => $cameras,
            'meta' => ['rows' => self::COMPARE_ROWS, 'use_cases' => $useCases],
        ]);
    }

    /**
     * Разбор и валидация фильтров из query string.
     *
     * @return array<string, mixed>
     */
    private function filters(QueryParams $params): array
    {
        $filters = [];

        if (($brand = $params->slug('brand')) !== null) {
            $filters['brand'] = $brand;
        }

        if (($useCase = $params->slug('use_case')) !== null) {
            if (!$this->useCases->exists($useCase)) {
                throw new HttpException(400, "Unknown use case \"{$useCase}\"");
            }
            $filters['use_case'] = $useCase;
        }

        if (($mounts = $params->slugList('mount')) !== []) {
            $filters['mounts'] = $mounts;
        }

        if (($types = $params->enumList('type', array_keys(CameraRepository::BODY_TYPE_NAMES))) !== []) {
            $filters['types'] = $types;
        }

        $sensors = [];
        foreach ($params->list('sensor') as $sensor) {
            // aps_c_canon — часть группы aps_c (старое значение фильтра)
            $sensor = $sensor === 'aps_c_canon' ? 'aps_c' : $sensor;
            $sensors[] = QueryParams::checkOneOf($sensor, array_keys(CameraRepository::SENSOR_GROUPS), 'sensor');
        }
        if ($sensors !== []) {
            $filters['sensors'] = array_values(array_unique($sensors));
        }

        if (($raw = $params->string('lens')) !== null) {
            [$brand, $mount, $slug] = QueryParams::checkLensKey($raw, 'lens');
            $filters['lens'] = $this->lenses->findForCompatibility($brand, $mount, $slug)
                ?? throw new HttpException(400, "Unknown lens \"{$raw}\"");
        }

        return $filters + $params->priceRange(self::MAX_PRICE);
    }
}
