<?php

namespace ApiMedia\Thumbnails\Rendering;

use ApiMedia\Thumbnails\Enums\Position;
use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;

/** @internal Normalizes both PHP and HTTP inputs before checking source-dependent bounds. */
final class Recipe
{
    /** @param list<array<string,mixed>> $operations */
    public static function normalize(?string $query, array $operations = [], ?array $allowed = null): array
    {
        $inputs = [];
        if ($query !== null && $query !== '') {
            foreach (explode('&', $query) as $pair) {
                $parts = explode('=', $pair, 2);
                if (count($parts) !== 2 || $parts[1] === '') {
                    throw new InvalidRecipe('Expected a non-empty key=value pair.');
                }
                $inputs[] = self::expand(urldecode($parts[0]), urldecode($parts[1]));
            }
        }
        $recipe = [];
        foreach ([...$inputs, ...$operations] as $fields) {
            foreach ($fields as $key => $value) {
                if (array_key_exists($key, $recipe) || ($allowed !== null && ! in_array($key, $allowed, true))) {
                    throw new InvalidRecipe("Duplicate or disallowed option: $key.");
                }
                $recipe[$key] = self::value($key, $value);
            }
        }

        $sized = isset($recipe['w']) || isset($recipe['h']);
        $both = isset($recipe['w'], $recipe['h']);
        if (isset($recipe['fit']) && ! $both) {
            throw new InvalidRecipe('An explicit fit requires both dimensions.');
        }
        if ($both) {
            $recipe['fit'] ??= 'contain';
        }
        $fit = $recipe['fit'] ?? null;
        if ((isset($recipe['upscale']) && (! $sized || $fit === 'stretch'))
            || (isset($recipe['focus']) && ($fit !== 'cover' || isset($recipe['pos'])))
            || (isset($recipe['pos']) && ! in_array($fit, ['cover', 'pad'], true))
            || (isset($recipe['pad-bg']) && $fit !== 'pad')
            || (isset($recipe['watermark-pos']) && ! isset($recipe['watermark']))) {
            throw new InvalidRecipe('Incompatible recipe options.');
        }

        if ($fit === 'cover') {
            $recipe['focus'] ??= Position::from($recipe['pos'] ?? 'center')->percentages();
            unset($recipe['pos']);
        } elseif ($fit === 'pad') {
            $recipe['pos'] ??= 'center';
            $recipe['pad-bg'] ??= '#ffffff';
        }
        if (isset($recipe['watermark'])) {
            if (! array_key_exists($recipe['watermark'], config('thumbnails.watermarks', []))) {
                throw new InvalidRecipe('Unknown watermark.');
            }
            $recipe['watermark-pos'] ??= 'bottom-right';
        }
        $recipe['format'] ??= self::value('format', config('thumbnails.format'));
        if ($recipe['format'] === 'png') {
            if (isset($recipe['quality'])) {
                throw new InvalidRecipe('PNG does not accept a visual quality setting.');
            }
        } else {
            $recipe['quality'] ??= self::value('quality', config('thumbnails.quality'));
        }
        if ($recipe['format'] === 'jpeg') {
            $recipe['background'] ??= '#ffffff';
        }
        foreach (['brightness' => 0, 'contrast' => 0, 'gamma' => 1.0, 'colorize' => [0, 0, 0],
            'greyscale' => 0, 'sepia' => 0, 'blur' => 0, 'sharpen' => 0.0, 'pixelate' => 1, 'upscale' => 0] as $key => $neutral) {
            if (($recipe[$key] ?? null) === $neutral) {
                unset($recipe[$key]);
            }
        }
        if (($recipe['border'][0] ?? null) === 0) {
            unset($recipe['border']);
        }
        ksort($recipe);

        return $recipe;
    }

    private static function expand(string $key, string $value): array
    {
        if ($key === 'zc') {
            $position = match ($value) {
                '1', 'C' => 'center', 'T' => 'top', 'B' => 'bottom', 'L' => 'left', 'R' => 'right',
                'TL' => 'top-left', 'TR' => 'top-right', 'BL' => 'bottom-left', 'BR' => 'bottom-right',
                default => throw new InvalidRecipe('Invalid zc anchor.'),
            };

            return ['fit' => 'cover', 'pos' => $position];
        }
        $key = match ($key) {
            'aoe' => 'upscale', 'f' => 'format', 'q' => 'quality', default => $key,
        };

        return [$key => $value];
    }

    private static function value(string $key, mixed $value): mixed
    {
        return match ($key) {
            'w', 'h' => self::integer($value, 1, 8192),
            'brightness' => self::integer($value, -100, 100),
            'contrast' => (int) self::decimal($value, -100, 100),
            'gamma' => self::decimal($value, 0.1, 9.99),
            'sharpen' => self::decimal($value, 0, 100),
            'quality', 'blur' => self::integer($value, 0, 100),
            'pixelate' => self::integer($value, 1, 100),
            'upscale', 'greyscale', 'sepia' => self::integer($value, 0, 1),
            'fit' => self::choice($value, ['contain', 'cover', 'pad', 'stretch']),
            'format' => self::choice($value === 'jpg' ? 'jpeg' : $value, ['jpeg', 'webp', 'png']),
            'pos', 'watermark-pos' => self::choice($value, array_column(Position::cases(), 'value')),
            'flip' => self::choice($value, ['horizontal', 'vertical']),
            'rotate' => (int) self::choice((string) $value, ['90', '180', '270']),
            'background', 'pad-bg' => self::color($value),
            'watermark' => is_string($value) && $value !== '' ? $value : throw new InvalidRecipe('Missing watermark name.'),
            'border', 'crop', 'focus', 'colorize' => self::tuple($key, $value),
            default => throw new InvalidRecipe("Unknown recipe option: $key."),
        };
    }

    private static function tuple(string $key, mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', $value);
        $count = match ($key) {
            'crop' => 4, 'colorize' => 3, default => 2,
        };
        if (count($items) !== $count) {
            throw new InvalidRecipe("Expected $count components for $key.");
        }

        return match ($key) {
            'crop' => [self::integer($items[0], 0, PHP_INT_MAX), self::integer($items[1], 0, PHP_INT_MAX),
                self::integer($items[2], 1, 8192), self::integer($items[3], 1, 8192)],
            'border' => [self::integer($items[0], 0, 8192), self::color($items[1])],
            'focus' => array_map(fn ($v) => self::decimal($v, 0, 100), $items),
            default => array_map(fn ($v) => self::integer($v, -100, 100), $items),
        };
    }

    private static function integer(mixed $value, int $min, int $max): int
    {
        if (! is_int($value) && (! is_string($value) || ! preg_match('/^-?[0-9]+$/D', $value))) {
            throw new InvalidRecipe('Expected an integer.');
        }
        if ($value < $min || $value > $max) {
            throw new InvalidRecipe("Expected an integer in [$min, $max].");
        }

        return (int) $value;
    }

    private static function decimal(mixed $value, float $min, float $max): float
    {
        if (! is_numeric($value) || (is_string($value) && ! preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $value))
            || ! is_finite((float) $value) || $value < $min || $value > $max) {
            throw new InvalidRecipe("Expected a decimal in [$min, $max].");
        }

        return (float) $value === 0.0 ? 0.0 : (float) $value;
    }

    private static function color(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^#?([a-f0-9]{6})$/iD', $value, $matches)) {
            throw new InvalidRecipe('Expected a six-digit RGB color.');
        }

        return '#'.strtolower($matches[1]);
    }

    private static function choice(mixed $value, array $allowed): string
    {
        if (! in_array($value, $allowed, true)) {
            throw new InvalidRecipe('Expected one of '.implode(', ', $allowed).'.');
        }

        return $value;
    }
}
