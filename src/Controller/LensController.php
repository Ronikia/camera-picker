<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\QueryParams;
use App\Repository\LensRepository;
use App\Repository\UseCaseRepository;

final class LensController
{
    private const MAX_LIMIT = 100;
    private const MAX_PRICE = 1_000_000;

    public function __construct(
        private readonly LensRepository $lenses,
        private readonly UseCaseRepository $useCases,
    ) {
    }

    /**
     * GET /api/lenses?use_case=portrait&mount=sony-e,canon-rf&kind=prime&price_min=200&price_max=1500
     *                &limit=20&offset=0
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

        return new JsonResponse([
            'data' => $result['items'],
            'meta' => ['total' => $result['total'], 'limit' => $limit, 'offset' => $offset],
        ]);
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

        return $filters + $params->priceRange(self::MAX_PRICE);
    }
}
