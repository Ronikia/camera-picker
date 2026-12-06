<?php

declare(strict_types=1);

namespace App\Scoring;

use PDO;

/**
 * Пересчитывает camera_use_cases.match и lens_use_cases.match для всех камер/объективов и всех сценариев.
 * Строки без оценки ИИ создаются с score = NULL. Оценки ИИ (score) не трогаются.
 * Транзакцией управляет вызывающий код.
 */
final class MatchRecalculator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly CameraMatcher $cameraMatcher = new CameraMatcher(),
        private readonly LensMatcher $lensMatcher = new LensMatcher(),
    ) {
    }

    /** @return array{cameras: int, lenses: int} сколько строк записано */
    public function recalculate(): array
    {
        $useCases = $this->pdo->query('SELECT slug, id FROM use_cases')->fetchAll(PDO::FETCH_KEY_PAIR);

        $cameras = $this->pdo->query(
            'SELECT c.id, c.megapixels, c.ibis, c.ibis_stops, c.video_max_resolution, c.video_max_fps,
                    c.iso_max, c.burst_fps, c.weather_sealed, c.weight_g, c.release_year,
                    sf.crop_factor
               FROM cameras c
               JOIN sensor_formats sf ON sf.code = c.sensor_format'
        )->fetchAll();

        $lenses = $this->pdo->query(
            'SELECT l.id, l.focal_min_mm, l.focal_max_mm, l.aperture_wide, l.aperture_tele,
                    l.autofocus, l.stabilization, l.weather_sealed, l.max_magnification, l.weight_g,
                    sf.crop_factor
               FROM lenses l
               JOIN sensor_formats sf ON sf.code = l.designed_for_format'
        )->fetchAll();

        return [
            'cameras' => $this->write(
                'camera_use_cases', 'camera_id', $cameras, $useCases,
                CameraMatcher::WEIGHTS, $this->cameraMatcher->match(...),
            ),
            'lenses'  => $this->write(
                'lens_use_cases', 'lens_id', $lenses, $useCases,
                LensMatcher::WEIGHTS, $this->lensMatcher->match(...),
            ),
        ];
    }

    /**
     * $table и $fk — только константы из кода выше, не из ввода.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, int>         $useCases slug => id
     * @param array<string, mixed>       $weights  сценарии, описанные в формуле
     * @param callable(string, array<string, mixed>, float, ?int): int $match
     */
    private function write(string $table, string $fk, array $items, array $useCases, array $weights, callable $match): int
    {
        // [item_id][use_case_id] => score
        $scores = [];
        $rows = $this->pdo->query("SELECT {$fk} AS item_id, use_case_id, score FROM {$table} WHERE score IS NOT NULL");
        foreach ($rows as $row) {
            $scores[$row['item_id']][$row['use_case_id']] = (int) $row['score'];
        }

        $upsert = $this->pdo->prepare(
            "INSERT INTO {$table} ({$fk}, use_case_id, match)
             VALUES (:item_id, :use_case_id, :match)
             ON CONFLICT ({$fk}, use_case_id) DO UPDATE SET match = EXCLUDED.match
             WHERE {$table}.match IS DISTINCT FROM EXCLUDED.match"
        );

        $count = 0;
        foreach ($items as $item) {
            foreach ($useCases as $slug => $useCaseId) {
                // Сценарий есть в БД, но не описан в формуле — пропускаем (новый сценарий без весов)
                if (!isset($weights[$slug])) {
                    continue;
                }
                $value = $match($slug, $item, (float) $item['crop_factor'], $scores[$item['id']][$useCaseId] ?? null);
                $upsert->execute(['item_id' => $item['id'], 'use_case_id' => $useCaseId, 'match' => $value]);
                $count++;
            }
        }

        return $count;
    }
}
