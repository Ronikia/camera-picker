<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Http\QueryParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryParamsTest extends TestCase
{
    private const SHAPE_LENS = 'must look like "brand:mount:slug"';
    private const SHAPE_CAMERA = 'must look like "brand:slug"';
    private const NOT_SLUG = 'must be a slug (a-z, 0-9, -)';

    // ---------- checkLensKey ----------

    /** @return iterable<string, array{string, array{string, string, string}}> */
    public static function validLensKeys(): iterable
    {
        yield 'typical' => ['sony:sony-e:fe-85-f1-8', ['sony', 'sony-e', 'fe-85-f1-8']];
        yield 'single chars' => ['a:b:c', ['a', 'b', 'c']];
        yield 'digits' => ['7artisans:m43:35-f0-95', ['7artisans', 'm43', '35-f0-95']];
        yield 'max length part' => [
            'sigma:l-mount:' . str_repeat('a', 128),
            ['sigma', 'l-mount', str_repeat('a', 128)],
        ];
    }

    /** @param array{string, string, string} $expected */
    #[DataProvider('validLensKeys')]
    public function testLensKeyValid(string $value, array $expected): void
    {
        self::assertSame($expected, QueryParams::checkLensKey($value, 'lens'));
    }

    /** @return iterable<string, array{string}> */
    public static function wrongShapeLensKeys(): iterable
    {
        yield 'empty string' => [''];
        yield 'one part' => ['sony'];
        yield 'two parts' => ['sony:fe-85-f1-8'];
        yield 'four parts' => ['sony:sony-e:fe-85:extra'];
        yield 'trailing colon after 3 parts' => ['sony:sony-e:fe-85:'];
    }

    #[DataProvider('wrongShapeLensKeys')]
    public function testLensKeyWrongNumberOfParts(string $value): void
    {
        $this->assertHttp400(
            fn () => QueryParams::checkLensKey($value, 'lens'),
            'Parameter "lens" ' . self::SHAPE_LENS,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSlugLensKeys(): iterable
    {
        yield 'empty middle' => ['sony::fe-85'];
        yield 'empty first' => [':sony-e:x'];
        yield 'empty last' => ['sony:sony-e:'];
        yield 'all empty' => ['::'];
        yield 'uppercase brand' => ['Sony:sony-e:fe-85'];
        yield 'uppercase slug' => ['sony:sony-e:FE-85'];
        yield 'space inside' => ['sony:sony e:fe-85'];
        yield 'leading space' => [' sony:sony-e:fe-85'];
        yield 'trailing space' => ['sony:sony-e:fe-85 '];
        yield 'underscore' => ['sony:sony_e:fe-85'];
        yield 'double hyphen' => ['sony:sony--e:fe-85'];
        yield 'leading hyphen' => ['sony:-sony-e:fe-85'];
        yield 'trailing hyphen' => ['sony:sony-e:fe-85-'];
        yield 'dot' => ['sony:sony-e:fe-1.8'];
        yield 'too long part (129)' => ['sigma:l-mount:' . str_repeat('a', 129)];
        yield 'too long brand (129)' => [str_repeat('b', 129) . ':l-mount:x'];
    }

    #[DataProvider('invalidSlugLensKeys')]
    public function testLensKeyInvalidSlugPart(string $value): void
    {
        $this->assertHttp400(
            fn () => QueryParams::checkLensKey($value, 'lens'),
            'Parameter "lens" ' . self::NOT_SLUG,
        );
    }

    public function testLensKeyMessageUsesGivenParameterName(): void
    {
        $this->assertHttp400(
            fn () => QueryParams::checkLensKey('sony:fe-85', 'lenses'),
            'Parameter "lenses" ' . self::SHAPE_LENS,
        );
        $this->assertHttp400(
            fn () => QueryParams::checkLensKey('sony:SONY-E:fe-85', 'compare'),
            'Parameter "compare" ' . self::NOT_SLUG,
        );
    }

    // ---------- checkCameraKey ----------

    /** @return iterable<string, array{string, array{string, string}}> */
    public static function validCameraKeys(): iterable
    {
        yield 'typical' => ['sony:a7-iv', ['sony', 'a7-iv']];
        yield 'digits' => ['canon:r5', ['canon', 'r5']];
        yield 'max length part' => ['nikon:' . str_repeat('z', 128), ['nikon', str_repeat('z', 128)]];
    }

    /** @param array{string, string} $expected */
    #[DataProvider('validCameraKeys')]
    public function testCameraKeyValid(string $value, array $expected): void
    {
        self::assertSame($expected, QueryParams::checkCameraKey($value, 'camera'));
    }

    /** @return iterable<string, array{string}> */
    public static function wrongShapeCameraKeys(): iterable
    {
        yield 'empty string' => [''];
        yield 'one part' => ['sony'];
        yield 'three parts' => ['sony:sony-e:a7-iv'];
    }

    #[DataProvider('wrongShapeCameraKeys')]
    public function testCameraKeyWrongNumberOfParts(string $value): void
    {
        $this->assertHttp400(
            fn () => QueryParams::checkCameraKey($value, 'camera'),
            'Parameter "camera" ' . self::SHAPE_CAMERA,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSlugCameraKeys(): iterable
    {
        yield 'empty first' => [':a7-iv'];
        yield 'empty last' => ['sony:'];
        yield 'uppercase' => ['sony:A7-IV'];
        yield 'space' => ['sony:a7 iv'];
        yield 'underscore' => ['sony:a7_iv'];
        yield 'double hyphen' => ['sony:a7--iv'];
        yield 'leading hyphen' => ['sony:-a7'];
        yield 'too long (129)' => ['sony:' . str_repeat('a', 129)];
    }

    #[DataProvider('invalidSlugCameraKeys')]
    public function testCameraKeyInvalidSlugPart(string $value): void
    {
        $this->assertHttp400(
            fn () => QueryParams::checkCameraKey($value, 'camera'),
            'Parameter "camera" ' . self::NOT_SLUG,
        );
    }

    public function testCameraKeyMessageUsesGivenParameterName(): void
    {
        $this->assertHttp400(
            fn () => QueryParams::checkCameraKey('sony', 'cameras'),
            'Parameter "cameras" ' . self::SHAPE_CAMERA,
        );
    }

    // ---------- helpers ----------

    private function assertHttp400(callable $fn, string $expectedMessage): void
    {
        try {
            $fn();
        } catch (HttpException $e) {
            self::assertSame(400, $e->status);
            self::assertSame($expectedMessage, $e->getMessage());
            return;
        }

        self::fail('Expected HttpException(400) was not thrown');
    }
}
