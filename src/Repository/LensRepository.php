<?php

declare(strict_types=1);

namespace App\Repository;

use App\Scoring\LensFit;
use App\Scoring\LensMatcher;
use PDO;

/**
 * Фильтры (значения уже провалидированы контроллером):
 *   brand?: string, use_case?: string,
 *   mounts?: list<string>, kinds?: list<string> (prime | zoom) — несколько значений = ИЛИ,
 *   price_min?: int, price_max?: int — объективы без цены при заданном бюджете не попадают,
 *   camera?: камера из CameraRepository::findForCompatibility() (с байонетом) — только совместимые объективы,
 *            у каждого появляется поле compatibility.
 * Разные фильтры объединяются через И.
 *
 * @phpstan-type Filters array{brand?: string, use_case?: string, mounts?: list<string>, kinds?: list<string>,
 *                             price_min?: int, price_max?: int, camera?: array<string, mixed>}
 */
final class LensRepository
{
    /** NUMERIC приходит из PDO строкой — приводим к числу для JSON */
    private const FLOAT_COLUMNS = [
        'focal_min_mm', 'focal_max_mm', 'aperture_wide', 'aperture_tele',
        'min_focus_m', 'max_magnification', 'filter_mm',
    ];

    /** Фикс — одно фокусное, зум — диапазон. Условия SQL — только отсюда */
    public const KINDS = [
        'prime' => ['name' => 'Фикс', 'sql' => 'l.focal_min_mm = l.focal_max_mm'],
        'zoom'  => ['name' => 'Зум',  'sql' => 'l.focal_min_mm < l.focal_max_mm'],
    ];

    /**
     * Байонеты объективов, которые камера принимает кроме своего (без переходников).
     * Камеры Canon EF-S принимают и объективы EF.
     */
    public const EXTRA_LENS_MOUNTS = [
        'canon-ef-s' => ['canon-ef'],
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

        $match = isset($filters['use_case']) ? 'lu.match' : 'NULL';
        $order = isset($filters['use_case'])
            ? 'lu.match DESC, b.name, l.model, l.id'
            : 'b.name, l.model, l.id';

        $count = $this->pdo->prepare("SELECT count(*) {$from}");
        $this->bindAll($count, $params);
        $count->execute();
        $total = (int) $count->fetchColumn();

        $stmt = $this->pdo->prepare(
            "SELECT l.slug, l.model,
                    b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name,
                    l.designed_for_format, sf.name AS format_name, sf.crop_factor,
                    l.focal_min_mm, l.focal_max_mm, l.aperture_wide, l.aperture_tele,
                    l.autofocus, l.stabilization, l.weather_sealed, l.min_focus_m, l.max_magnification,
                    l.filter_mm, l.weight_g, l.price_usd, l.release_year, l.verified, {$match} AS match
             {$from}
             ORDER BY {$order}
             LIMIT :limit OFFSET :offset"
        );
        $this->bindAll($stmt, $params);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $camera = $filters['camera'] ?? null;
        $items = array_map(
            fn (array $row): array => $this->mapRow($row, $camera),
            $stmt->fetchAll(),
        );

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Объективы для таблицы сравнения в порядке $keys; у каждого matches: { use_case slug: 0..100 }.
     * Неизвестные ключи пропускаются.
     *
     * @param list<array{0: string, 1: string, 2: string}> $keys [brand, mount, slug]
     * @return list<array<string, mixed>>
     */
    public function findForComparison(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $params = [];
        $triples = [];
        foreach ($keys as $i => [$brand, $mount, $slug]) {
            $triples[] = "(:brand{$i}, :mount{$i}, :slug{$i})";
            $params["brand{$i}"] = $brand;
            $params["mount{$i}"] = $mount;
            $params["slug{$i}"] = $slug;
        }

        $stmt = $this->pdo->prepare(
            'SELECT l.id, l.slug, l.model,
                    b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name,
                    l.designed_for_format, sf.name AS format_name, sf.crop_factor,
                    l.focal_min_mm, l.focal_max_mm, l.aperture_wide, l.aperture_tele,
                    l.autofocus, l.stabilization, l.weather_sealed, l.min_focus_m, l.max_magnification,
                    l.filter_mm, l.weight_g, l.price_usd, l.release_year, l.verified, NULL AS match
               FROM lenses l
               JOIN brands b ON b.id = l.brand_id
               JOIN mounts m ON m.id = l.mount_id
               JOIN sensor_formats sf ON sf.code = l.designed_for_format
              WHERE (b.slug, m.slug, l.slug) IN (' . implode(', ', $triples) . ')'
        );
        $this->bindAll($stmt, $params);
        $stmt->execute();

        // id => объектив; ключ «бренд:байонет:slug» => id — чтобы вернуть в порядке запроса
        $byKey = [];
        $lenses = [];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['id'];
            unset($row['id']);
            $lenses[$id] = $this->mapRow($row);
            unset($lenses[$id]['match']); // вместо него matches по всем сценариям
            $byKey["{$row['brand_slug']}:{$row['mount_slug']}:{$row['slug']}"] = $id;
        }
        if ($lenses === []) {
            return [];
        }

        $matches = $this->pdo->prepare(
            'SELECT lu.lens_id, u.slug, lu.match
               FROM lens_use_cases lu
               JOIN use_cases u ON u.id = lu.use_case_id
              WHERE lu.lens_id = ANY (CAST(:ids AS int[]))
              ORDER BY u.sort_order'
        );
        $matches->execute(['ids' => '{' . implode(',', array_keys($lenses)) . '}']);
        foreach ($matches as $row) {
            $lenses[$row['lens_id']]['matches'][$row['slug']] = (int) $row['match'];
        }

        $result = [];
        foreach ($keys as [$brand, $mount, $slug]) {
            $id = $byKey["{$brand}:{$mount}:{$slug}"] ?? null;
            if ($id !== null) {
                $result[] = $lenses[$id] + ['matches' => []];
            }
        }

        return $result;
    }

    /**
     * Счётчики для панели фильтров: каждая группа — с учётом всех ОСТАЛЬНЫХ фильтров, без своего.
     *
     * @param Filters $filters
     * @return array{
     *     mounts: list<array{slug: string, name: string, count: int}>,
     *     kinds: list<array{code: string, name: string, count: int}>,
     *     price: array{min: ?int, max: ?int}
     * }
     */
    public function facets(array $filters): array
    {
        return [
            'mounts' => $this->mountFacet($filters),
            'kinds'  => $this->kindFacet($filters),
            'price'  => $this->priceRange($filters),
        ];
    }

    /**
     * @param Filters $filters
     * @return list<array{slug: string, name: string, count: int}>
     */
    private function mountFacet(array $filters): array
    {
        [$from, $params] = $this->filteredFrom($filters, exclude: 'mounts');

        // Байонеты, у которых вообще есть объективы; порядок постоянный (по общему числу)
        $stmt = $this->pdo->prepare(
            "WITH filtered AS (SELECT l.id, l.mount_id {$from})
             SELECT m.slug, m.name, count(f.id) AS count
               FROM mounts m
               JOIN (SELECT mount_id, count(*) AS total FROM lenses GROUP BY mount_id) t ON t.mount_id = m.id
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
    private function kindFacet(array $filters): array
    {
        [$from, $params] = $this->filteredFrom($filters, exclude: 'kinds');

        $columns = [];
        foreach (self::KINDS as $code => $kind) {
            $columns[] = "count(*) FILTER (WHERE {$kind['sql']}) AS {$code}";
        }

        $stmt = $this->pdo->prepare('SELECT ' . implode(', ', $columns) . " {$from}");
        $this->bindAll($stmt, $params);
        $stmt->execute();
        $counts = $stmt->fetch();

        $result = [];
        foreach (self::KINDS as $code => $kind) {
            $result[] = ['code' => $code, 'name' => $kind['name'], 'count' => (int) $counts[$code]];
        }

        return $result;
    }

    /**
     * @param Filters $filters
     * @return array{min: ?int, max: ?int}
     */
    private function priceRange(array $filters): array
    {
        [$from, $params] = $this->filteredFrom($filters, exclude: 'price');

        $stmt = $this->pdo->prepare("SELECT min(l.price_usd), max(l.price_usd) {$from}");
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
     * $exclude — группа фильтров, которую не применять (mounts | kinds | price), для счётчиков.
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
        if ($exclude !== 'kinds' && !empty($filters['kinds'])) {
            $conditions = array_map(static fn (string $k): string => self::KINDS[$k]['sql'], $filters['kinds']);
            $where[] = '(' . implode(' OR ', $conditions) . ')';
        }
        if ($exclude !== 'price' && isset($filters['price_min'])) {
            $where[] = 'l.price_usd >= :price_min';
            $params['price_min'] = $filters['price_min'];
        }
        if ($exclude !== 'price' && isset($filters['price_max'])) {
            $where[] = 'l.price_usd <= :price_max';
            $params['price_max'] = $filters['price_max'];
        }
        if (isset($filters['camera'])) {
            // Совместимость не участвует в счётчиках как отдельная группа — применяется всегда
            $lensMounts = self::lensMountsFor($filters['camera']['mount']['slug']);
            $where[] = 'm.slug IN (' . $this->placeholders('camera_mount', $lensMounts, $params) . ')';
        }
        if (isset($filters['use_case'])) {
            $join = ' JOIN lens_use_cases lu ON lu.lens_id = l.id
                      JOIN use_cases u ON u.id = lu.use_case_id AND u.slug = :use_case';
            $where[] = 'lu.match >= :min_match';
            $params['use_case'] = $filters['use_case'];
            $params['min_match'] = LensMatcher::RELEVANT_MIN;
        }

        $from = 'FROM lenses l
                 JOIN brands b ON b.id = l.brand_id
                 JOIN mounts m ON m.id = l.mount_id
                 JOIN sensor_formats sf ON sf.code = l.designed_for_format'
              . $join
              . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));

        return [$from, $params];
    }

    /**
     * @return list<string> байонеты объективов, которые подходят к камере с байонетом $cameraMount
     */
    public static function lensMountsFor(string $cameraMount): array
    {
        return [$cameraMount, ...(self::EXTRA_LENS_MOUNTS[$cameraMount] ?? [])];
    }

    /**
     * @return list<string> байонеты камер, которые принимают объектив с байонетом $lensMount
     */
    public static function cameraMountsFor(string $lensMount): array
    {
        $result = [$lensMount];
        foreach (self::EXTRA_LENS_MOUNTS as $cameraMount => $lensMounts) {
            if (in_array($lensMount, $lensMounts, true)) {
                $result[] = $cameraMount;
            }
        }

        return $result;
    }

    /**
     * Объектив для подбора камер: байонет, кроп формата, фокусное.
     *
     * @return array{slug: string, model: string, brand: array{slug: string, name: string},
     *               mount: array{slug: string, name: string}, crop_factor: float,
     *               focal_min_mm: float, focal_max_mm: float}|null
     */
    public function findForCompatibility(string $brand, string $mount, string $slug): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.slug, l.model, b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name, sf.crop_factor,
                    l.focal_min_mm, l.focal_max_mm
               FROM lenses l
               JOIN brands b ON b.id = l.brand_id
               JOIN mounts m ON m.id = l.mount_id
               JOIN sensor_formats sf ON sf.code = l.designed_for_format
              WHERE b.slug = :brand AND m.slug = :mount AND l.slug = :slug'
        );
        $stmt->execute(['brand' => $brand, 'mount' => $mount, 'slug' => $slug]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'slug'         => $row['slug'],
            'model'        => $row['model'],
            'brand'        => ['slug' => $row['brand_slug'], 'name' => $row['brand_name']],
            'mount'        => ['slug' => $row['mount_slug'], 'name' => $row['mount_name']],
            'crop_factor'  => (float) $row['crop_factor'],
            'focal_min_mm' => (float) $row['focal_min_mm'],
            'focal_max_mm' => (float) $row['focal_max_mm'],
        ];
    }

    /**
     * Полная карточка объектива для страницы: поля как в списке (без match) + описание, источник,
     * дата обновления и проценты по всем сценариям.
     *
     * @return array<string, mixed>|null
     */
    public function findDetail(string $brand, string $mount, string $slug): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.id, l.slug, l.model,
                    b.slug AS brand_slug, b.name AS brand_name,
                    m.slug AS mount_slug, m.name AS mount_name,
                    l.designed_for_format, sf.name AS format_name, sf.crop_factor,
                    l.focal_min_mm, l.focal_max_mm, l.aperture_wide, l.aperture_tele,
                    l.autofocus, l.stabilization, l.weather_sealed, l.min_focus_m, l.max_magnification,
                    l.filter_mm, l.weight_g, l.price_usd, l.release_year, l.verified, NULL AS match,
                    l.description, l.source_url, l.updated_at
               FROM lenses l
               JOIN brands b ON b.id = l.brand_id
               JOIN mounts m ON m.id = l.mount_id
               JOIN sensor_formats sf ON sf.code = l.designed_for_format
              WHERE b.slug = :brand AND m.slug = :mount AND l.slug = :slug'
        );
        $stmt->execute(['brand' => $brand, 'mount' => $mount, 'slug' => $slug]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $id = (int) $row['id'];
        unset($row['id']);
        $row['updated_at'] = (new \DateTimeImmutable($row['updated_at']))->format(\DATE_ATOM);
        $lens = $this->mapRow($row);
        unset($lens['match']);

        $useCases = $this->pdo->prepare(
            'SELECT u.slug, u.name, COALESCE(lu.match, 0) AS match, lu.score
               FROM use_cases u
               LEFT JOIN lens_use_cases lu ON lu.use_case_id = u.id AND lu.lens_id = :id
              ORDER BY u.sort_order'
        );
        $useCases->execute(['id' => $id]);
        $lens['use_cases'] = array_map(static fn (array $r): array => [
            'slug'  => $r['slug'],
            'name'  => $r['name'],
            'match' => (int) $r['match'],
            'score' => $r['score'] === null ? null : (int) $r['score'],
        ], $useCases->fetchAll());

        return $lens;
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
     * @param array<string, mixed>|null $camera камера из фильтра — тогда добавляется compatibility
     * @return array<string, mixed>
     */
    private function mapRow(array $row, ?array $camera = null): array
    {
        foreach (self::FLOAT_COLUMNS as $column) {
            if ($row[$column] !== null) {
                $row[$column] = (float) $row[$column];
            }
        }
        $crop = (float) $row['crop_factor'];

        return [
            'slug'                => $row['slug'],
            'model'               => $row['model'],
            'brand'               => ['slug' => $row['brand_slug'], 'name' => $row['brand_name']],
            'mount'               => ['slug' => $row['mount_slug'], 'name' => $row['mount_name']],
            'designed_for_format' => ['code' => $row['designed_for_format'], 'name' => $row['format_name']],
            'kind'                => $row['focal_min_mm'] === $row['focal_max_mm'] ? 'prime' : 'zoom',
            // Эквивалентное фокусное (на полном кадре), округлённое до мм
            'focal_equiv_min_mm'  => (int) round($row['focal_min_mm'] * $crop),
            'focal_equiv_max_mm'  => (int) round($row['focal_max_mm'] * $crop),
            'compatibility'       => $camera === null ? null : LensFit::calculate(
                (float) $row['crop_factor'],
                $camera['crop_factor'],
                $camera['megapixels'],
                $row['focal_min_mm'],
                $row['focal_max_mm'],
            ),
        ] + array_diff_key($row, array_flip([
            'slug', 'model', 'brand_slug', 'brand_name', 'mount_slug', 'mount_name',
            'designed_for_format', 'format_name', 'crop_factor',
        ]));
    }
}
