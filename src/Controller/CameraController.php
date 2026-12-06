<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\QueryParams;
use App\Repository\CameraRepository;
use App\Repository\UseCaseRepository;

final class CameraController
{
    private const MAX_LIMIT = 100;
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
     * GET /api/cameras/facets — счётчики для панели фильтров (те же параметры фильтров, что у index).
     *
     * @param array<string, mixed> $query
     */
    public function facets(array $query): JsonResponse
    {
        return new JsonResponse(['data' => $this->cameras->facets($this->filters(new QueryParams($query)))]);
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

        return $filters + $params->priceRange(self::MAX_PRICE);
    }
}
