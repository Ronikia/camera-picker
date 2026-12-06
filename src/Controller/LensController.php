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

        $parts = explode(':', $raw);
        if (count($parts) !== 2) {
            throw new HttpException(400, 'Parameter "camera" must look like "brand:slug"');
        }
        [$brand, $slug] = $parts;
        QueryParams::checkSlug($brand, 'camera');
        QueryParams::checkSlug($slug, 'camera');

        $camera = $this->cameras->findForCompatibility($brand, $slug)
            ?? throw new HttpException(400, "Unknown camera \"{$raw}\"");
        if ($camera['mount'] === null) {
            throw new HttpException(400, "Camera \"{$raw}\" has a built-in lens");
        }

        return $camera;
    }
}
