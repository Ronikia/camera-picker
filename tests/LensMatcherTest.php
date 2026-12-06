<?php

declare(strict_types=1);

namespace Tests;

use App\Scoring\LensMatcher;
use PHPUnit\Framework\TestCase;

final class LensMatcherTest extends TestCase
{
    private const FULL_FRAME = 1.0;
    private const APS_C = 1.53;

    private LensMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new LensMatcher();
    }

    public function testWeightsOfEveryUseCaseSumToOne(): void
    {
        foreach (LensMatcher::WEIGHTS as $useCase => $weights) {
            self::assertEqualsWithDelta(1.0, array_sum($weights), 1e-9, $useCase);
            self::assertArrayHasKey($useCase, LensMatcher::FOCAL_RANGES, $useCase);
        }
    }

    public function testPortraitPrefersFastShortTele(): void
    {
        $tele85 = $this->lens(85, 85, 1.8);
        $wide24 = $this->lens(24, 24, 1.8);
        $slow85 = $this->lens(85, 85, 5.6);

        $score = fn (array $l): int => $this->matcher->match('portrait', $l, self::FULL_FRAME);
        self::assertGreaterThan($score($wide24), $score($tele85));
        self::assertGreaterThan($score($slow85), $score($tele85));
    }

    public function testCropFactorTurnsStandardIntoPortraitFocal(): void
    {
        // 56 мм на APS-C ≈ 85 мм на полном кадре; на полном кадре 56 мм — короче портретного диапазона
        $lens = $this->lens(56, 56, 1.2);

        self::assertGreaterThan(
            $this->matcher->match('portrait', $lens, self::FULL_FRAME),
            $this->matcher->match('portrait', $lens, self::APS_C),
        );
    }

    public function testWildlifeNeedsLongTele(): void
    {
        self::assertGreaterThan(
            $this->matcher->match('wildlife', $this->lens(70, 200, 2.8), self::FULL_FRAME),
            $this->matcher->match('wildlife', $this->lens(200, 600, 5.6, 6.3), self::FULL_FRAME),
        );
    }

    public function testMacroDependsOnMagnification(): void
    {
        $macro = $this->lens(100, 100, 2.8, null, ['max_magnification' => 1.0]);
        $regular = $this->lens(100, 100, 2.8, null, ['max_magnification' => 0.15]);

        self::assertGreaterThanOrEqual(LensMatcher::RELEVANT_MIN, $this->matcher->match('macro', $macro, self::FULL_FRAME));
        self::assertLessThan(LensMatcher::RELEVANT_MIN, $this->matcher->match('macro', $regular, self::FULL_FRAME));
    }

    public function testTravelPrefersLightSuperzoom(): void
    {
        $superzoom = $this->lens(24, 200, 4, 6.3, ['weight_g' => 570]);
        $heavyPrime = $this->lens(50, 50, 1.2, null, ['weight_g' => 1090]);

        self::assertGreaterThan(
            $this->matcher->match('travel', $heavyPrime, self::FULL_FRAME),
            $this->matcher->match('travel', $superzoom, self::FULL_FRAME),
        );
    }

    public function testScoreIsWithinBounds(): void
    {
        foreach (array_keys(LensMatcher::WEIGHTS) as $useCase) {
            foreach ([null, 1, 5] as $ai) {
                $match = $this->matcher->match($useCase, $this->lens(10, 800, 1.0, 8.0), self::FULL_FRAME, $ai);
                self::assertGreaterThanOrEqual(0, $match, $useCase);
                self::assertLessThanOrEqual(100, $match, $useCase);
            }
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function lens(float $min, float $max, float $wide, ?float $tele = null, array $overrides = []): array
    {
        return $overrides + [
            'focal_min_mm'      => $min,
            'focal_max_mm'      => $max,
            'aperture_wide'     => $wide,
            'aperture_tele'     => $tele ?? $wide,
            'autofocus'         => true,
            'stabilization'     => null,
            'weather_sealed'    => null,
            'max_magnification' => 0.2,
            'weight_g'          => 500,
        ];
    }
}
