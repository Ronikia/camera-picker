<?php

declare(strict_types=1);

namespace App\Scoring;

/**
 * Процент соответствия камеры сценарию съёмки (0–100).
 *
 * 1. Каждая характеристика превращается в «фактор» 0..1 (чем больше, тем лучше).
 * 2. Для сценария факторы складываются с весами из WEIGHTS → оценка по характеристикам 0..100.
 * 3. Если ИИ поставил оценку 1–5, итог = 60% оценки ИИ + 40% характеристик,
 *    иначе — только характеристики.
 *
 * Неизвестная характеристика (null) даёт нейтральные 0.5, чтобы пробелы в данных не топили камеру.
 */
final class CameraMatcher
{
    /** Веса факторов по сценариям; сумма весов сценария = 1 */
    public const WEIGHTS = [
        'portrait'  => ['sensor' => 0.45, 'megapixels' => 0.25, 'modern' => 0.20, 'ibis' => 0.10],
        'landscape' => ['megapixels' => 0.40, 'sensor' => 0.30, 'weather' => 0.20, 'modern' => 0.10],
        'street'    => ['light' => 0.45, 'sensor' => 0.20, 'modern' => 0.20, 'ibis' => 0.15],
        'sport'     => ['burst' => 0.50, 'modern' => 0.25, 'weather' => 0.15, 'sensor' => 0.10],
        'wildlife'  => ['burst' => 0.40, 'megapixels' => 0.20, 'weather' => 0.20, 'modern' => 0.20],
        'event'     => ['iso' => 0.35, 'sensor' => 0.25, 'ibis' => 0.20, 'modern' => 0.20],
        'video'     => ['video' => 0.55, 'ibis' => 0.25, 'modern' => 0.20],
        'travel'    => ['light' => 0.40, 'weather' => 0.20, 'megapixels' => 0.20, 'modern' => 0.20],
        // Для макро камера вторична — всё решает объектив (будет на этапе объективов)
        'macro'     => ['megapixels' => 0.40, 'ibis' => 0.35, 'modern' => 0.25],
        'astro'     => ['sensor' => 0.45, 'iso' => 0.35, 'modern' => 0.20],
    ];

    /** С какого процента камера считается подходящей сценарию (показывается в подборе) */
    public const RELEVANT_MIN = 60;

    private const AI_WEIGHT = 0.6;
    private const UNKNOWN = 0.5;

    private const VIDEO_RESOLUTION = [
        'hd' => 0.2, 'fhd' => 0.4, '4k' => 0.7, '5k' => 0.8, '6k' => 0.9, '7k' => 0.95, '8k' => 1.0,
    ];

    /**
     * @param array<string, mixed> $camera строка камеры: megapixels, ibis, ibis_stops, video_max_resolution,
     *        video_max_fps, iso_max, burst_fps, weather_sealed, weight_g, release_year
     * @param float    $cropFactor кроп-фактор матрицы (из sensor_formats)
     * @param int|null $aiScore    оценка ИИ 1–5 для этого сценария, если есть
     */
    public function match(string $useCase, array $camera, float $cropFactor, ?int $aiScore = null): int
    {
        $weights = self::WEIGHTS[$useCase] ?? throw new \InvalidArgumentException("Unknown use case: {$useCase}");

        $specs = 0.0;
        foreach ($weights as $factor => $weight) {
            $specs += $weight * $this->factor($factor, $camera, $cropFactor);
        }
        $specs *= 100;

        if ($aiScore === null) {
            return (int) round($specs);
        }

        $ai = ($aiScore - 1) / 4 * 100; // 1 → 0, 5 → 100
        return (int) round(self::AI_WEIGHT * $ai + (1 - self::AI_WEIGHT) * $specs);
    }

    /**
     * @param array<string, mixed> $c
     */
    private function factor(string $name, array $c, float $cropFactor): float
    {
        return match ($name) {
            // Полный кадр = 1; APS-C ≈ 0.65; M43 = 0.5; 1" ≈ 0.37; средний формат тоже 1
            'sensor'     => min(1.0, 1 / $cropFactor),
            'megapixels' => self::scale($c['megapixels'] ?? null, 12, 60),
            'burst'      => self::scale($c['burst_fps'] ?? null, 3, 30),
            // ISO растёт ступенями ×2 — шкала логарифмическая (6400 → 0, 204800 → 1)
            'iso'        => isset($c['iso_max'])
                ? self::scale(log((float) $c['iso_max'], 2), log(6400, 2), log(204800, 2))
                : self::UNKNOWN,
            'video'      => $this->video($c),
            'ibis'       => match ($c['ibis'] ?? null) {
                true    => 0.5 + 0.5 * self::scale($c['ibis_stops'] ?? null, 3, 8),
                false   => 0.0,
                default => self::UNKNOWN,
            },
            'weather'    => match ($c['weather_sealed'] ?? null) {
                true    => 1.0,
                false   => 0.0,
                default => self::UNKNOWN,
            },
            // Лёгкость: 300 г и меньше → 1, 1100 г и больше → 0
            'light'      => isset($c['weight_g']) ? 1 - self::scale($c['weight_g'], 300, 1100) : self::UNKNOWN,
            // Новизна как косвенный признак автофокуса/процессора
            'modern'     => self::scale($c['release_year'] ?? null, 2012, 2025),
            default      => throw new \LogicException("Unknown factor: {$name}"),
        };
    }

    /**
     * @param array<string, mixed> $c
     */
    private function video(array $c): float
    {
        $resolution = $c['video_max_resolution'] ?? null;
        if ($resolution === null) {
            return 0.0; // видео не указано — считаем, что камера для видео не подходит
        }

        $fps = self::scale($c['video_max_fps'] ?? null, 24, 120);

        return 0.7 * (self::VIDEO_RESOLUTION[$resolution] ?? self::UNKNOWN) + 0.3 * $fps;
    }

    /**
     * Линейно переводит значение в 0..1 между $min и $max (с обрезкой); null → нейтральное значение.
     */
    private static function scale(int|float|string|null $value, float $min, float $max): float
    {
        if ($value === null) {
            return self::UNKNOWN;
        }

        return max(0.0, min(1.0, ((float) $value - $min) / ($max - $min)));
    }
}
