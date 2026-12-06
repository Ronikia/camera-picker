<?php

declare(strict_types=1);

namespace App\Scoring;

/**
 * Процент соответствия объектива сценарию съёмки (0–100). Схема та же, что у CameraMatcher:
 * факторы 0..1 → взвешенная сумма по WEIGHTS → 60% оценки ИИ + 40% характеристик (если оценка есть).
 *
 * Главный фактор — эквивалентное фокусное: фокусное × кроп-фактор формата, под который сделан объектив
 * (56 мм для APS-C ведёт себя как 85 мм на полном кадре).
 */
final class LensMatcher
{
    /** Веса факторов по сценариям; сумма весов сценария = 1 */
    public const WEIGHTS = [
        'portrait'  => ['focal' => 0.45, 'aperture' => 0.40, 'af' => 0.15],
        'landscape' => ['focal' => 0.55, 'weather' => 0.30, 'light' => 0.15],
        'street'    => ['focal' => 0.45, 'light' => 0.35, 'aperture' => 0.20],
        'sport'     => ['focal' => 0.45, 'af' => 0.20, 'aperture' => 0.20, 'stab' => 0.15],
        'wildlife'  => ['focal' => 0.55, 'af' => 0.15, 'stab' => 0.15, 'weather' => 0.15],
        'event'     => ['focal' => 0.35, 'aperture' => 0.40, 'af' => 0.15, 'stab' => 0.10],
        'video'     => ['focal' => 0.30, 'stab' => 0.30, 'af' => 0.20, 'zoom' => 0.20],
        'travel'    => ['zoom' => 0.35, 'light' => 0.30, 'focal' => 0.20, 'weather' => 0.15],
        'macro'     => ['magnification' => 0.75, 'stab' => 0.15, 'af' => 0.10],
        'astro'     => ['focal' => 0.45, 'aperture' => 0.55],
    ];

    /** Лучший диапазон эквивалентного фокусного по сценариям, мм */
    public const FOCAL_RANGES = [
        'portrait'  => [70, 135],
        'landscape' => [14, 28],
        'street'    => [28, 50],
        'sport'     => [200, 600],
        'wildlife'  => [400, 800],
        'event'     => [24, 105],
        'video'     => [16, 50],
        'travel'    => [24, 100],
        'macro'     => [90, 105],
        'astro'     => [14, 24],
    ];

    /** С какого процента объектив считается подходящим сценарию */
    public const RELEVANT_MIN = 60;

    private const AI_WEIGHT = 0.6;
    private const UNKNOWN = 0.5;

    /** Насколько ступеней фокусного (×2) можно промахнуться мимо диапазона до нуля */
    private const FOCAL_TOLERANCE_STOPS = 1.5;

    /**
     * @param array<string, mixed> $lens строка объектива: focal_min_mm, focal_max_mm, aperture_wide, aperture_tele,
     *        autofocus, stabilization, weather_sealed, max_magnification, weight_g
     * @param float    $cropFactor кроп-фактор формата, под который сделан объектив
     * @param int|null $aiScore    оценка ИИ 1–5 для этого сценария, если есть
     */
    public function match(string $useCase, array $lens, float $cropFactor, ?int $aiScore = null): int
    {
        $weights = self::WEIGHTS[$useCase] ?? throw new \InvalidArgumentException("Unknown use case: {$useCase}");

        $specs = 0.0;
        foreach ($weights as $factor => $weight) {
            $specs += $weight * $this->factor($factor, $useCase, $lens, $cropFactor);
        }
        $specs *= 100;

        if ($aiScore === null) {
            return (int) round($specs);
        }

        $ai = ($aiScore - 1) / 4 * 100; // 1 → 0, 5 → 100
        return (int) round(self::AI_WEIGHT * $ai + (1 - self::AI_WEIGHT) * $specs);
    }

    /**
     * @param array<string, mixed> $l
     */
    private function factor(string $name, string $useCase, array $l, float $cropFactor): float
    {
        return match ($name) {
            'focal'         => $this->focal($useCase, $l, $cropFactor),
            // Светосила: среднее по концам зума; f/5.6 → 0, f/1.2 → 1, шкала по ступеням (log2)
            'aperture'      => self::scale(
                -log(((float) $l['aperture_wide'] + (float) $l['aperture_tele']) / 2, 2),
                -log(5.6, 2),
                -log(1.2, 2),
            ),
            'af'            => ($l['autofocus'] ?? true) ? 1.0 : 0.0,
            'stab'          => self::flag($l['stabilization'] ?? null),
            'weather'       => self::flag($l['weather_sealed'] ?? null),
            // Лёгкость: 200 г и меньше → 1, 1200 г и больше → 0
            'light'         => isset($l['weight_g']) ? 1 - self::scale($l['weight_g'], 200, 1200) : self::UNKNOWN,
            // Кратность зума: фикс → 0, 10× и больше → 1 (логарифмически)
            'zoom'          => self::scale(log((float) $l['focal_max_mm'] / (float) $l['focal_min_mm'], 2), 0, log(10, 2)),
            // Увеличение: 0.2× (обычный объектив) → 0, 1:1 → 1
            'magnification' => self::scale($l['max_magnification'] ?? null, 0.2, 1.0),
            default         => throw new \LogicException("Unknown factor: {$name}"),
        };
    }

    /**
     * 1, если диапазон объектива (в эквиваленте) пересекается с лучшим диапазоном сценария,
     * иначе линейно падает до 0 за FOCAL_TOLERANCE_STOPS ступеней (×2) промаха.
     *
     * @param array<string, mixed> $l
     */
    private function focal(string $useCase, array $l, float $cropFactor): float
    {
        [$low, $high] = self::FOCAL_RANGES[$useCase];
        $min = (float) $l['focal_min_mm'] * $cropFactor;
        $max = (float) $l['focal_max_mm'] * $cropFactor;

        $miss = match (true) {
            $max < $low  => log($low / $max, 2),   // слишком короткий
            $min > $high => log($min / $high, 2),  // слишком длинный
            default      => 0.0,
        };

        return max(0.0, 1 - $miss / self::FOCAL_TOLERANCE_STOPS);
    }

    private static function flag(?bool $value): float
    {
        return match ($value) {
            true    => 1.0,
            false   => 0.0,
            default => self::UNKNOWN,
        };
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
