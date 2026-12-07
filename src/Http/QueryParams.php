<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Разбор и валидация параметров query string. Любая ошибка → HttpException(400) с понятным текстом.
 */
final class QueryParams
{
    private const SLUG_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';
    private const MAX_LIST_ITEMS = 20;

    /**
     * @param array<string, mixed> $query обычно $_GET
     */
    public function __construct(private readonly array $query)
    {
    }

    public function string(string $name): ?string
    {
        if (!isset($this->query[$name]) || $this->query[$name] === '') {
            return null;
        }
        // ?brand[]=x даёт массив — отвергаем
        if (!is_string($this->query[$name])) {
            throw new HttpException(400, "Parameter \"{$name}\" must be a string");
        }

        return $this->query[$name];
    }

    public function slug(string $name): ?string
    {
        $value = $this->string($name);

        return $value === null ? null : self::checkSlug($value, $name);
    }

    /**
     * Список через запятую: "sony-e,canon-rf" → ["sony-e", "canon-rf"] (пустые и повторы убираются).
     *
     * @return list<string>
     */
    public function list(string $name): array
    {
        $raw = $this->string($name);
        if ($raw === null) {
            return [];
        }

        $items = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), 'strlen')));
        if (count($items) > self::MAX_LIST_ITEMS) {
            throw new HttpException(400, "Parameter \"{$name}\" accepts at most " . self::MAX_LIST_ITEMS . ' values');
        }

        return $items;
    }

    /** @return list<string> */
    public function slugList(string $name): array
    {
        return array_map(static fn (string $v): string => self::checkSlug($v, $name), $this->list($name));
    }

    /**
     * @param list<string> $allowed
     * @return list<string>
     */
    public function enumList(string $name, array $allowed): array
    {
        return array_map(static fn (string $v): string => self::checkOneOf($v, $allowed, $name), $this->list($name));
    }

    public function int(string $name, int $default, int $min, int $max): int
    {
        return $this->optionalInt($name, $min, $max) ?? $default;
    }

    public function optionalInt(string $name, int $min, int $max): ?int
    {
        $raw = $this->string($name);
        if ($raw === null) {
            return null;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) {
            throw new HttpException(400, "Parameter \"{$name}\" must be an integer between {$min} and {$max}");
        }

        return $value;
    }

    /**
     * Бюджет price_min / price_max: оба необязательны, min не больше max.
     *
     * @return array{price_min?: int, price_max?: int}
     */
    public function priceRange(int $maxPrice): array
    {
        $min = $this->optionalInt('price_min', 0, $maxPrice);
        $max = $this->optionalInt('price_max', 0, $maxPrice);
        if ($min !== null && $max !== null && $min > $max) {
            throw new HttpException(400, 'Parameter "price_min" must not be greater than "price_max"');
        }

        return array_filter(['price_min' => $min, 'price_max' => $max], static fn (?int $v): bool => $v !== null);
    }

    /**
     * Ключ камеры «бренд:slug» → [brand, slug].
     *
     * @return array{0: string, 1: string}
     */
    public static function checkCameraKey(string $value, string $name): array
    {
        $parts = explode(':', $value);
        if (count($parts) !== 2) {
            throw new HttpException(400, "Parameter \"{$name}\" must look like \"brand:slug\"");
        }

        return [self::checkSlug($parts[0], $name), self::checkSlug($parts[1], $name)];
    }

    /**
     * Ключ объектива «бренд:байонет:slug» → [brand, mount, slug].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function checkLensKey(string $value, string $name): array
    {
        $parts = explode(':', $value);
        if (count($parts) !== 3) {
            throw new HttpException(400, "Parameter \"{$name}\" must look like \"brand:mount:slug\"");
        }

        return [self::checkSlug($parts[0], $name), self::checkSlug($parts[1], $name), self::checkSlug($parts[2], $name)];
    }

    public static function checkSlug(string $value, string $name): string
    {
        if (strlen($value) > 128 || !preg_match(self::SLUG_PATTERN, $value)) {
            throw new HttpException(400, "Parameter \"{$name}\" must be a slug (a-z, 0-9, -)");
        }

        return $value;
    }

    /**
     * @param list<string> $allowed
     */
    public static function checkOneOf(string $value, array $allowed, string $name): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new HttpException(400, "Parameter \"{$name}\" must be one of: " . implode(', ', $allowed));
        }

        return $value;
    }
}
