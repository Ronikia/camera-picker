<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\QueryParams;
use App\Repository\CameraRepository;
use App\Repository\LensRepository;
use App\Repository\UseCaseRepository;

final class LensController
{
    private const MAX_LIMIT = 100;
    private const MAX_PRICE = 1_000_000;
    public const MAX_COMPARE = 4;

    /**
     * Строки таблицы сравнения: подпись, единица, какое значение лучше
     * (higher | lower | null — не сравнивается). Для да/нет «higher» значит «да лучше».
     * key — поле объекта объектива. Исключения: `focal` и `focal_equiv` — составные строки,
     * отдельных полей в данных нет: фронтенд собирает их из focal_min_mm/focal_max_mm
     * и focal_equiv_min_mm/focal_equiv_max_mm.
     */
    private const COMPARE_ROWS = [
        ['key' => 'designed_for_format', 'label' => 'Формат',                     'unit' => null, 'better' => null],
        ['key' => 'mount',               'label' => 'Байонет',                    'unit' => null, 'better' => null],
        ['key' => 'focal',               'label' => 'Фокусное',                   'unit' => 'мм', 'better' => null],
        ['key' => 'focal_equiv',         'label' => 'Экв. фокусное',              'unit' => 'мм', 'better' => null],
        ['key' => 'aperture_wide',       'label' => 'Светосила',                  'unit' => null, 'better' => 'lower'],
        ['key' => 'autofocus',           'label' => 'Автофокус',                  'unit' => null, 'better' => 'higher'],
        ['key' => 'stabilization',       'label' => 'Стабилизация',               'unit' => null, 'better' => 'higher'],
        ['key' => 'weather_sealed',      'label' => 'Защита от погоды',           'unit' => null, 'better' => 'higher'],
        ['key' => 'min_focus_m',         'label' => 'Мин. дистанция фокусировки', 'unit' => 'м',  'better' => 'lower'],
        ['key' => 'max_magnification',   'label' => 'Макс. увеличение',           'unit' => '×',  'better' => 'higher'],
        ['key' => 'filter_mm',           'label' => 'Фильтр',                     'unit' => 'мм', 'better' => null],
        ['key' => 'weight_g',            'label' => 'Вес',                        'unit' => 'г',  'better' => 'lower'],
        ['key' => 'price_usd',           'label' => 'Цена',                       'unit' => '$',  'better' => 'lower'],
        ['key' => 'release_year',        'label' => 'Год',                        'unit' => null, 'better' => null],
    ];

    public function __construct(
        private readonly LensRepository $lenses,
        private readonly UseCaseRepository $useCases,
        private readonly CameraRepository $cameras,
    ) {
    }

    /**
     * GET /api/lenses?use_case=portrait&mount=sony-e,canon-rf&kind=prime&price_min=200&price_max=1500
     *                &camera=sony:alpha-7-iv&limit=20&offset=0
     *
     * С camera в meta.camera — камера, для которой подобраны объективы (для плашки «Подбор для: …»).
     *
     * @param array<string, mixed> $query
     */
    public function index(array $query): JsonResponse
    {
        $params = new QueryParams($query);
        $filters = $this->filters($params);
        $limit = $params->int('limit', 50, 1, self::MAX_LIMIT);
        $offset = $params->int('offset', 0, 0, PHP_INT_MAX);

        $result = $this->lenses->search($filters, $limit, $offset);

        $meta = ['total' => $result['total'], 'limit' => $limit, 'offset' => $offset];
        if (isset($filters['camera'])) {
            $camera = $filters['camera'];
            $meta['camera'] = [
                'slug'       => $camera['slug'],
                'model'      => $camera['model'],
                'brand'      => $camera['brand'],
                'mount'      => $camera['mount'],
                'megapixels' => $camera['megapixels'],
            ];
        }

        return new JsonResponse(['data' => $result['items'], 'meta' => $meta]);
    }

    /**
     * GET /api/lenses/{brand}/{mount}/{slug} — полная карточка объектива.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $params сегменты пути
     */
    public function show(array $query, array $params): JsonResponse
    {
        $brand = QueryParams::checkSlug($params['brand'] ?? '', 'brand');
        $mount = QueryParams::checkSlug($params['mount'] ?? '', 'mount');
        $slug = QueryParams::checkSlug($params['slug'] ?? '', 'slug');

        $lens = $this->lenses->findDetail($brand, $mount, $slug)
            ?? throw new HttpException(404, 'Lens not found');

        return new JsonResponse(['data' => $lens]);
    }

    /**
     * GET /api/lenses/facets — счётчики для панели фильтров (те же параметры фильтров, что у index).
     *
     * @param array<string, mixed> $query
     */
    public function facets(array $query): JsonResponse
    {
        return new JsonResponse(['data' => $this->lenses->facets($this->filters(new QueryParams($query)))]);
    }

    /**
     * GET /api/lenses/compare?items=sony:sony-e:fe-85-f1-8,sigma:sony-e:85-f1-4-dg-dn —
     * до MAX_COMPARE объективов в порядке items, у каждого matches: { use_case slug: 0..100 }.
     * В meta — строки таблицы и список сценариев.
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
            throw new HttpException(400, 'At most ' . self::MAX_COMPARE . ' lenses can be compared');
        }

        $keys = array_map(static fn (string $item): array => QueryParams::checkLensKey($item, 'items'), $items);
        $lenses = $this->lenses->findForComparison($keys);

        if (count($lenses) !== count($keys)) {
            $found = array_map(
                static fn (array $l): string => "{$l['brand']['slug']}:{$l['mount']['slug']}:{$l['slug']}",
                $lenses,
            );
            $missing = array_values(array_diff($items, $found));
            throw new HttpException(400, "Unknown lens \"{$missing[0]}\"");
        }

        $useCases = array_map(
            static fn (array $u): array => ['slug' => $u['slug'], 'name' => $u['name']],
            $this->useCases->all(),
        );

        return new JsonResponse([
            'data' => $lenses,
            'meta' => ['rows' => self::COMPARE_ROWS, 'use_cases' => $useCases],
        ]);
    }

    /**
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

        if (($kinds = $params->enumList('kind', array_keys(LensRepository::KINDS))) !== []) {
            $filters['kinds'] = array_values(array_unique($kinds));
        }

        if (($camera = $this->camera($params)) !== null) {
            $filters['camera'] = $camera;
        }

        return $filters + $params->priceRange(self::MAX_PRICE);
    }

    /**
     * camera=brand:slug → камера с байонетом (или 400).
     *
     * @return array<string, mixed>|null
     */
    private function camera(QueryParams $params): ?array
    {
        $raw = $params->string('camera');
        if ($raw === null) {
            return null;
        }

        [$brand, $slug] = QueryParams::checkCameraKey($raw, 'camera');

        $camera = $this->cameras->findForCompatibility($brand, $slug)
            ?? throw new HttpException(400, "Unknown camera \"{$raw}\"");
        if ($camera['mount'] === null) {
            throw new HttpException(400, "Camera \"{$raw}\" has a built-in lens");
        }

        return $camera;
    }
}
