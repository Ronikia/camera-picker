<?php

declare(strict_types=1);

namespace Tests;

use App\Scoring\CameraMatcher;
use PHPUnit\Framework\TestCase;

final class CameraMatcherTest extends TestCase
{
    private const FULL_FRAME = 1.0;
    private const APS_C = 1.53;

    private CameraMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new CameraMatcher();
    }

    public function testWeightsOfEveryUseCaseSumToOne(): void
    {
        foreach (CameraMatcher::WEIGHTS as $useCase => $weights) {
            self::assertEqualsWithDelta(1.0, array_sum($weights), 1e-9, $useCase);
        }
    }

    public function testFasterBurstRanksHigherForSport(): void
    {
        $slow = $this->camera(['burst_fps' => 5]);
        $fast = $this->camera(['burst_fps' => 30]);

        self::assertGreaterThan(
            $this->matcher->match('sport', $slow, self::FULL_FRAME),
            $this->matcher->match('sport', $fast, self::FULL_FRAME),
        );
    }

    public function testLargerSensorRanksHigherForPortrait(): void
    {
        $camera = $this->camera();

        self::assertGreaterThan(
            $this->matcher->match('portrait', $camera, self::APS_C),
            $this->matcher->match('portrait', $camera, self::FULL_FRAME),
        );
    }

    public function testLighterCameraRanksHigherForTravel(): void
    {
        self::assertGreaterThan(
            $this->matcher->match('travel', $this->camera(['weight_g' => 1000]), self::FULL_FRAME),
            $this->matcher->match('travel', $this->camera(['weight_g' => 350]), self::FULL_FRAME),
        );
    }

    public function testAiScoreDominatesButSpecsBreakTies(): void
    {
        $weak = $this->camera(['megapixels' => 16, 'release_year' => 2014]);
        $strong = $this->camera(['megapixels' => 45, 'release_year' => 2024]);

        // Одинаковая оценка ИИ — различает характеристики
        self::assertGreaterThan(
            $this->matcher->match('portrait', $weak, self::FULL_FRAME, 5),
            $this->matcher->match('portrait', $strong, self::FULL_FRAME, 5),
        );
        // Оценка ИИ 5 против 2 перевешивает лучшие характеристики
        self::assertGreaterThan(
            $this->matcher->match('portrait', $strong, self::FULL_FRAME, 2),
            $this->matcher->match('portrait', $weak, self::FULL_FRAME, 5),
        );
    }

    public function testResultIsAlwaysWithin0And100(): void
    {
        $best = $this->camera([
            'megapixels' => 100, 'ibis' => true, 'ibis_stops' => 8, 'video_max_resolution' => '8k',
            'video_max_fps' => 120, 'iso_max' => 409600, 'burst_fps' => 120, 'weather_sealed' => true,
            'weight_g' => 200, 'release_year' => 2030,
        ]);
        $worst = $this->camera([
            'megapixels' => 1, 'ibis' => false, 'video_max_resolution' => null, 'iso_max' => 100,
            'burst_fps' => 1, 'weather_sealed' => false, 'weight_g' => 3000, 'release_year' => 1995,
        ]);

        foreach (array_keys(CameraMatcher::WEIGHTS) as $useCase) {
            foreach ([[$best, 0.79, 5], [$worst, 2.73, 1], [$best, 1.0, null]] as [$camera, $crop, $ai]) {
                $match = $this->matcher->match($useCase, $camera, $crop, $ai);
                self::assertGreaterThanOrEqual(0, $match, $useCase);
                self::assertLessThanOrEqual(100, $match, $useCase);
            }
        }
    }

    public function testUnknownSpecsAreNeutralNotZero(): void
    {
        $unknown = $this->camera(['iso_max' => null]);
        $bad = $this->camera(['iso_max' => 3200]);

        self::assertGreaterThan(
            $this->matcher->match('astro', $bad, self::FULL_FRAME),
            $this->matcher->match('astro', $unknown, self::FULL_FRAME),
        );
    }

    public function testUnknownUseCaseThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->matcher->match('cooking', $this->camera(), self::FULL_FRAME);
    }

    /**
     * Средняя камера; $overrides меняет отдельные характеристики.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function camera(array $overrides = []): array
    {
        return $overrides + [
            'megapixels' => 24, 'ibis' => true, 'ibis_stops' => 5, 'video_max_resolution' => '4k',
            'video_max_fps' => 60, 'iso_max' => 51200, 'burst_fps' => 10, 'weather_sealed' => true,
            'weight_g' => 650, 'release_year' => 2020,
        ];
    }
}
