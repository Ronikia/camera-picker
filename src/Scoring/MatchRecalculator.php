<?php

declare(strict_types=1);

namespace App\Scoring;

use PDO;

/**
 * Пересчитывает camera_use_cases.match для всех камер и всех сценариев.
 * Строки без оценки ИИ создаются с score = NULL. Оценки ИИ (score) не трогаются.
 * Транзакцией управляет вызывающий код.
 */
final class MatchRecalculator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly CameraMatcher $matcher = new CameraMatcher(),
    ) {
    }

    /** @return int сколько строк записано */
    public function recalculate(): int
    {
        $cameras = $this->pdo->query(
            'SELECT c.id, c.megapixels, c.ibis, c.ibis_stops, c.video_max_resolution, c.video_max_fps,
                    c.iso_max, c.burst_fps, c.weather_sealed, c.weight_g, c.release_year,
                    sf.crop_factor
               FROM cameras c
               JOIN sensor_formats sf ON sf.code = c.sensor_format'
        )->fetchAll();

        $useCases = $this->pdo->query('SELECT slug, id FROM use_cases')->fetchAll(PDO::FETCH_KEY_PAIR);

        // [camera_id][use_case_id] => score
        $scores = [];
        $rows = $this->pdo->query('SELECT camera_id, use_case_id, score FROM camera_use_cases WHERE score IS NOT NULL');
        foreach ($rows as $row) {
            $scores[$row['camera_id']][$row['use_case_id']] = (int) $row['score'];
        }

        $upsert = $this->pdo->prepare(
            'INSERT INTO camera_use_cases (camera_id, use_case_id, match)
             VALUES (:camera_id, :use_case_id, :match)
             ON CONFLICT (camera_id, use_case_id) DO UPDATE SET match = EXCLUDED.match
             WHERE camera_use_cases.match IS DISTINCT FROM EXCLUDED.match'
        );

        $count = 0;
        foreach ($cameras as $camera) {
            foreach ($useCases as $slug => $useCaseId) {
                // Сценарий есть в БД, но не описан в формуле — пропускаем (новый сценарий без весов)
                if (!isset(CameraMatcher::WEIGHTS[$slug])) {
                    continue;
                }
                $match = $this->matcher->match(
                    $slug,
                    $camera,
                    (float) $camera['crop_factor'],
                    $scores[$camera['id']][$useCaseId] ?? null,
                );
                $upsert->execute(['camera_id' => $camera['id'], 'use_case_id' => $useCaseId, 'match' => $match]);
                $count++;
            }
        }

        return $count;
    }
}
