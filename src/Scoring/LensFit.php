<?php

declare(strict_types=1);

namespace App\Scoring;

/**
 * Как объектив работает на камере (общий расчёт для /api/lenses?camera= и /api/cameras?lens=):
 *  - crop_mode: объектив рассчитан на меньший кадр, чем матрица (APS-C объектив на полном кадре) —
 *    камера снимает с обрезкой, megapixels_on_camera — сколько мегапикселей остаётся;
 *  - focal_on_camera_*: эквивалентное фокусное на этой камере (кроп = больший из кропа камеры и объектива).
 */
final class LensFit
{
    /**
     * @return array{via: string, crop_mode: bool, megapixels_on_camera: ?float,
     *               focal_on_camera_min_mm: int, focal_on_camera_max_mm: int}
     */
    public static function calculate(
        float $lensCrop,
        float $cameraCrop,
        ?float $cameraMegapixels,
        float $focalMinMm,
        float $focalMaxMm,
    ): array {
        $cropMode = $lensCrop > $cameraCrop;
        $effectiveCrop = max($lensCrop, $cameraCrop);

        $megapixels = null;
        if ($cameraMegapixels !== null) {
            $megapixels = $cropMode
                ? round($cameraMegapixels * ($cameraCrop / $lensCrop) ** 2, 1)
                : $cameraMegapixels;
        }

        return [
            'via'                    => 'native',
            'crop_mode'              => $cropMode,
            'megapixels_on_camera'   => $megapixels,
            'focal_on_camera_min_mm' => (int) round($focalMinMm * $effectiveCrop),
            'focal_on_camera_max_mm' => (int) round($focalMaxMm * $effectiveCrop),
        ];
    }
}
