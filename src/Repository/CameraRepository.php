<?php

declare(strict_types=1);

namespace App\Repository;

use App\Scoring\CameraMatcher;
use App\Scoring\LensFit;
use PDO;

/**
 * Фильтры (значения уже провалидированы контроллером):
 *   brand?: string, use_case?: string,
 *   mounts?: list<string>, sensors?: list<string>, types?: list<string>  — несколько значений = ИЛИ,
 *   price_min?: int, price_max?: int  — камеры без цены при заданном бюджете не попадают,
 *   lens?: объектив из LensRepository::findForCompatibility() — только камеры, принимающие его без переходников;
 *          у каждой камеры появляется поле compatibility.
 * Разные фильтры объединяются через И.
 *
 * @phpstan-type Filters array{brand?: string, use_case?: string, mounts?: list<string>, sensors?: list<string>,
 *                             types?: list<string>, price_min?: int, price_max?: int, lens?: array<string, mixed>}
 */
final class CameraRepository
{
    /** NUMERIC приходит из PDO строкой — приводим к числу для JSON */
    private const FLOAT_COLUMNS = ['megapixels', 'ibis_stops', 'burst_fps'];

    /** Группы матриц для фильтра и счётчиков: APS-C Canon (кроп 1.6) показываем вместе с APS-C */
    public const SENSOR_GROUPS = [
        'medium_format' => ['medium_format'],
        'full_frame'    => ['full_frame'],
        'aps_c'         => ['aps_c', 'aps_c_canon'],
        'm43'           => ['m43'],
        'one_inch'      => ['one_inch'],
    ];

    public const BODY_TYPE_NAMES = [
        'mirrorless'  => 'Беззеркальная',
        'dslr'        => 'Зеркальная',
        'rangefinder' => 'Дальномерная',
        'compact'     => 'Компакт',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param Filters $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        [$from, $params] = $this->filteredFrom($filters);

        $match = isset($filters['use_case']) ? 'cu.match' : 'NULL';
        $order = isset($filters['use_case'])
            ? 'cu.match DESC, b.name, c.model, c.id'
            : 'b.name, c.model, c.id';

        $count = $this->pdo->prepare("SELECT count(*) {$from}");
        $this->bindAll($count, $params);
        $count->execute();
        $total = (int) $count->fetchColumn();

        $stmt = $this->pdo->prepare(
            "SELECT c.slug, c.model,
                    b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name,
                    c.body_type, c.sensor_format, sf.name AS sensor_format_name,
                    c.megapixels, c.ibis, c.ibis_stops, c.video_max_resolution, c.video_max_fps,
                    c.iso_max, c.burst_fps, c.weather_sealed, c.weight_g, c.price_usd,
                    c.release_year, c.verified, {$match} AS match, sf.crop_factor
             {$from}
             ORDER BY {$order}
             LIMIT :limit OFFSET :offset"
        );
        $this->bindAll($stmt, $params);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $lens = $filters['lens'] ?? null;
        $items = array_map(fn (array $row): array => $this->mapRow($row, $lens), $stmt->fetchAll());

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Камеры для сравнения — в порядке $keys, с процентами по всем сценариям (matches: slug => 0..100).
     * Ключи, которых нет в БД, в ответ не попадают — их проверяет вызывающий код.
     *
     * @param list<array{0: string, 1: string}> $keys [brand slug, camera slug]
     * @return list<array<string, mixed>>
     */
    public function findForComparison(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $params = [];
        $pairs = [];
        foreach ($keys as $i => [$brand, $slug]) {
            $pairs[] = "(:brand{$i}, :slug{$i})";
            $params["brand{$i}"] = $brand;
            $params["slug{$i}"] = $slug;
        }

        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.slug, c.model,
                    b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name,
                    c.body_type, c.sensor_format, sf.name AS sensor_format_name,
                    c.megapixels, c.ibis, c.ibis_stops, c.video_max_resolution, c.video_max_fps,
                    c.iso_max, c.burst_fps, c.weather_sealed, c.weight_g, c.price_usd,
                    c.release_year, c.verified, NULL AS match
               FROM cameras c
               JOIN brands b ON b.id = c.brand_id
               LEFT JOIN mounts m ON m.id = c.mount_id
               JOIN sensor_formats sf ON sf.code = c.sensor_format
              WHERE (b.slug, c.slug) IN (' . implode(', ', $pairs) . ')'
        );
        $this->bindAll($stmt, $params);
        $stmt->execute();

        // id => камера; ключ «бренд:slug» => id — чтобы вернуть в порядке запроса
        $byKey = [];
        $cameras = [];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['id'];
            unset($row['id']);
            $cameras[$id] = $this->mapRow($row);
            unset($cameras[$id]['match']); // вместо него matches по всем сценариям
            $byKey["{$row['brand_slug']}:{$row['slug']}"] = $id;
        }
        if ($cameras === []) {
            return [];
        }

        $matches = $this->pdo->prepare(
            'SELECT cu.camera_id, u.slug, cu.match
               FROM camera_use_cases cu
               JOIN use_cases u ON u.id = cu.use_case_id
              WHERE cu.camera_id = ANY (CAST(:ids AS int[]))
              ORDER BY u.sort_order'
        );
        $matches->execute(['ids' => '{' . implode(',', array_keys($cameras)) . '}']);
        foreach ($matches as $row) {
            $cameras[$row['camera_id']]['matches'][$row['slug']] = (int) $row['match'];
        }

        $result = [];
        foreach ($keys as [$brand, $slug]) {
            $id = $byKey["{$brand}:{$slug}"] ?? null;
            if ($id !== null) {
                $result[] = $cameras[$id] + ['matches' => []];
            }
        }

        return $result;
    }

    /**
     * Полная карточка камеры для страницы: поля как в списке (без match) + описание, источник,
     * дата обновления и проценты по всем сценариям.
     *
     * @return array<string, mixed>|null
     */
    public function findDetail(string $brand, string $slug): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.slug, c.model,
                    b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name,
                    c.body_type, c.sensor_format, sf.name AS sensor_format_name,
                    c.megapixels, c.ibis, c.ibis_stops, c.video_max_resolution, c.video_max_fps,
                    c.iso_max, c.burst_fps, c.weather_sealed, c.weight_g, c.price_usd,
                    c.release_year, c.verified, NULL AS match,
                    c.description, c.source_url, c.updated_at
               FROM cameras c
               JOIN brands b ON b.id = c.brand_id
               LEFT JOIN mounts m ON m.id = c.mount_id
               JOIN sensor_formats sf ON sf.code = c.sensor_format
              WHERE b.slug = :brand AND c.slug = :slug'
        );
        $stmt->execute(['brand' => $brand, 'slug' => $slug]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $id = (int) $row['id'];
        unset($row['id']);
        $row['updated_at'] = (new \DateTimeImmutable($row['updated_at']))->format(\DATE_ATOM);
        $camera = $this->mapRow($row);
        unset($camera['match']);

        $useCases = $this->pdo->prepare(
            'SELECT u.slug, u.name, COALESCE(cu.match, 0) AS match, cu.score
               FROM use_cases u
               LEFT JOIN camera_use_cases cu ON cu.use_case_id = u.id AND cu.camera_id = :id
              ORDER BY u.sort_order'
        );
        $useCases->execute(['id' => $id]);
        $camera['use_cases'] = array_map(static fn (array $r): array => [
            'slug'  => $r['slug'],
            'name'  => $r['name'],
            'match' => (int) $r['match'],
            'score' => $r['score'] === null ? null : (int) $r['score'],
        ], $useCases->fetchAll());

        return $camera;
    }

    /**
     * Камера для подбора совместимых объективов: байонет, кроп матрицы, мегапиксели.
     *
     * @return array{slug: string, model: string, brand: array{slug: string, name: string},
     *               mount: ?array{slug: string, name: string}, crop_factor: float, megapixels: ?float}|null
     */
    public function findForCompatibility(string $brand, string $slug): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.slug, c.model, b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name, sf.crop_factor, c.megapixels
               FROM cameras c
               JOIN brands b ON b.id = c.brand_id
               LEFT JOIN mounts m ON m.id = c.mount_id
               JOIN sensor_formats sf ON sf.code = c.sensor_format
              WHERE b.slug = :brand AND c.slug = :slug'
        );
        $stmt->execute(['brand' => $brand, 'slug' => $slug]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'slug'        => $row['slug'],
            'model'       => $row['model'],
            'brand'       => ['slug' => $row['brand_slug'], 'name' => $row['brand_name']],
            'mount'       => $row['mount_slug'] === null ? null : ['slug' => $row['mount_slug'], 'name' => $row['mount_name']],
            'crop_factor' => (float) $row['crop_factor'],
            'megapixels'  => $row['megapixels'] === null ? null : (float) $row['megapixels'],
        ];
    }

    /**
     * Счётчики для панели фильтров. Каждая группа считается с учётом всех ОСТАЛЬНЫХ фильтров,
     * но без своего: число у байонета показывает, сколько камер будет, если отметить и его.
     *
     * @param Filters $filters
     * @return array{
     *     mounts: list<array{slug: string, name: string, count: int}>,
     *     sensors: list<array{code: string, name: string, count: int}>,
     *     types: list<array{code: string, name: string, count: int}>,
     *     price: array{min: ?int, max: ?int}
     * }
     */
    public function facets(array $filters): array
    {
        return [
            'mounts'  => $this->mountFacet($filters),
            'sensors' => $this->sensorFacet($filters),
            'types'   => $this->typeFacet($filters),
            'price'   => $this->priceRange($filters),
        ];
    }

    /**
     * @param Filters $filters
     * @return list<array{slug: string, name: string, count: int}>
     */
    private function mountFacet(array $filters): array
    {
        [$from, $params] = $this->filteredFrom($filters, exclude: 'mounts');

        // Байонеты, у которых вообще есть камеры; порядок постоянный (по общему числу камер),
        // чтобы галочки не прыгали при смене фильтров
        $stmt = $this->pdo->prepare(
            "WITH filtered AS (SELECT c.id, c.mount_id {$from})
             SELECT m.slug, m.name, count(f.id) AS count
               FROM mounts m
               JOIN (SELECT mount_id, count(*) AS total FROM cameras WHERE mount_id IS NOT NULL GROUP BY mount_id) t
                 ON t.mount_id = m.id
               LEFT JOIN filtered f ON f.mount_id = m.id
              GROUP BY m.id, t.total
              ORDER BY t.total DESC, m.name"
        );
        $this->bindAll($stmt, $params);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * @param Filters $filters
     * @return list<array{code: string, name: string, count: int}>
     */
    private function sensorFacet(array $filters): array
    {
        [$from, $params] = $this->filteredFrom($filters, exclude: 'sensors');

        $stmt = $this->pdo->prepare("SELECT c.sensor_format, count(*) {$from} GROUP BY c.sensor_format");
        $this->bindAll($stmt, $params);
        $stmt->execute();
        $counts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $names = $this->pdo->query('SELECT code, name FROM sensor_formats')->fetchAll(PDO::FETCH_KEY_PAIR);

        $result = [];
        foreach (self::SENSOR_GROUPS as $group => $codes) {
            $count = 0;
            foreach ($codes as $code) {
                $count += (int) ($counts[$code] ?? 0);
            }
            $result[] = ['code' => $group, 'name' => $names[$group], 'count' => $count];
        }

        return $result;
    }

    /**
     * @param Filters $filters
     * @return list<array{code: string, name: string, count: int}>
     */
    private function typeFacet(array $filters): array
    {
        [$from, $params] = $this->filteredFrom($filters, exclude: 'types');

        $stmt = $this->pdo->prepare("SELECT c.body_type, count(*) {$from} GROUP BY c.body_type");
        $this->bindAll($stmt, $params);
        $stmt->execute();
        $counts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $result = [];
        foreach (self::BODY_TYPE_NAMES as $code => $name) {
            $result[] = ['code' => $code, 'name' => $name, 'count' => (int) ($counts[$code] ?? 0)];
        }

        return $result;
    }

    /**
     * Границы бюджета для слайдера — по камерам, подходящим под остальные фильтры.
     *
     * @param Filters $filters
     * @return array{min: ?int, max: ?int}
     */
    private function priceRange(array $filters): array
    {
        [$from, $params] = $this->filteredFrom($filters, exclude: 'price');

        $stmt = $this->pdo->prepare("SELECT min(c.price_usd), max(c.price_usd) {$from}");
        $this->bindAll($stmt, $params);
        $stmt->execute();
        [$min, $max] = $stmt->fetch(PDO::FETCH_NUM);

        return [
            'min' => $min === null ? null : (int) $min,
            'max' => $max === null ? null : (int) $max,
        ];
    }

    /**
     * FROM + JOIN + WHERE для выбранных фильтров.
     * $exclude — группа фильтров, которую не применять (mounts | sensors | types | price), для счётчиков.
     *
     * @param Filters $filters
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function filteredFrom(array $filters, ?string $exclude = null): array
    {
        $join = '';
        $where = [];
        $params = [];

        if (isset($filters['brand'])) {
            $where[] = 'b.slug = :brand';
            $params['brand'] = $filters['brand'];
        }
        if ($exclude !== 'mounts' && !empty($filters['mounts'])) {
            $where[] = 'm.slug IN (' . $this->placeholders('mount', $filters['mounts'], $params) . ')';
        }
        if ($exclude !== 'types' && !empty($filters['types'])) {
            $where[] = 'c.body_type IN (' . $this->placeholders('type', $filters['types'], $params) . ')';
        }
        if ($exclude !== 'sensors' && !empty($filters['sensors'])) {
            $codes = array_merge(...array_map(static fn (string $g): array => self::SENSOR_GROUPS[$g], $filters['sensors']));
            $where[] = 'c.sensor_format IN (' . $this->placeholders('sensor', $codes, $params) . ')';
        }
        if ($exclude !== 'price' && isset($filters['price_min'])) {
            $where[] = 'c.price_usd >= :price_min';
            $params['price_min'] = $filters['price_min'];
        }
        if ($exclude !== 'price' && isset($filters['price_max'])) {
            $where[] = 'c.price_usd <= :price_max';
            $params['price_max'] = $filters['price_max'];
        }
        if (isset($filters['lens'])) {
            // Совместимость не участвует в счётчиках как отдельная группа — применяется всегда
            $cameraMounts = LensRepository::cameraMountsFor($filters['lens']['mount']['slug']);
            $where[] = 'm.slug IN (' . $this->placeholders('lens_mount', $cameraMounts, $params) . ')';
        }
        if (isset($filters['use_case'])) {
            // Соответствие сценарию: процент из camera_use_cases, только подходящие камеры
            $join = ' JOIN camera_use_cases cu ON cu.camera_id = c.id
                      JOIN use_cases u ON u.id = cu.use_case_id AND u.slug = :use_case';
            $where[] = 'cu.match >= :min_match';
            $params['use_case'] = $filters['use_case'];
            $params['min_match'] = CameraMatcher::RELEVANT_MIN;
        }

        $from = 'FROM cameras c
                 JOIN brands b ON b.id = c.brand_id
                 LEFT JOIN mounts m ON m.id = c.mount_id
                 JOIN sensor_formats sf ON sf.code = c.sensor_format'
              . $join
              . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));

        return [$from, $params];
    }

    /**
     * Плейсхолдеры для IN (...): :mount0, :mount1, ... — значения добавляются в $params.
     *
     * @param list<string> $values
     * @param array<string, int|string> $params
     */
    private function placeholders(string $prefix, array $values, array &$params): string
    {
        $names = [];
        foreach (array_values($values) as $i => $value) {
            $params["{$prefix}{$i}"] = $value;
            $names[] = ":{$prefix}{$i}";
        }

        return implode(', ', $names);
    }

    /**
     * @param array<string, int|string> $params
     */
    private function bindAll(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $name => $value) {
            $stmt->bindValue(":{$name}", $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }

    /**
     * @param array<string, mixed>      $row
     * @param array<string, mixed>|null $lens объектив из фильтра — тогда добавляется compatibility
     * @return array<string, mixed>
     */
    private function mapRow(array $row, ?array $lens = null): array
    {
        foreach (self::FLOAT_COLUMNS as $column) {
            if ($row[$column] !== null) {
                $row[$column] = (float) $row[$column];
            }
        }

        $compatibility = $lens === null ? [] : ['compatibility' => LensFit::calculate(
            $lens['crop_factor'],
            (float) $row['crop_factor'],
            $row['megapixels'],
            $lens['focal_min_mm'],
            $lens['focal_max_mm'],
        )];

        return [
            'slug'          => $row['slug'],
            'model'         => $row['model'],
            'brand'         => ['slug' => $row['brand_slug'], 'name' => $row['brand_name']],
            'mount'         => $row['mount_slug'] === null
                ? null
                : ['slug' => $row['mount_slug'], 'name' => $row['mount_name']],
            'body_type'     => $row['body_type'],
            'sensor_format' => ['code' => $row['sensor_format'], 'name' => $row['sensor_format_name']],
        ] + $compatibility + array_diff_key($row, array_flip([
            'slug', 'model', 'brand_slug', 'brand_name', 'mount_slug', 'mount_name',
            'body_type', 'sensor_format', 'sensor_format_name', 'crop_factor',
        ]));
    }
}
