<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use LogicException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class MediaFeature
{
    private const array INTEGERS = ['color' => 8, 'color-index' => 0, 'monochrome' => 0];
    private const array RANGES = ['width', 'height', 'aspect-ratio', 'resolution', 'color', 'color-index', 'monochrome'];

    public bool $bySize;

    private function __construct(MediaValues $media, string $name, public bool $matches)
    {
        $this->bySize = $media->usesViewport || in_array($name, ['width', 'height', 'aspect-ratio', 'orientation'], true);
    }

    // Under CSS Paged Media, both sets of queries must use the original sheet size before any `@page` rules
    // apply.
    private static function featureName(string $name): string
    {
        return match ($name) {
            'device-width' => 'width',
            'device-height' => 'height',
            'device-aspect-ratio' => 'aspect-ratio',
            default => $name,
        };
    }

    public static function evaluate(string $term, Paper $paper, Font $font, ?string $source = null): self
    {
        $media = new MediaValues($paper, $font);
        $expression = trim(substr($term, 1, -1));
        $source ??= $term;
        if (preg_match('/\A(?:(min|max)-)?([a-z-]++)(?:\s*:\s*(.+))?\z/s', $expression, $parts)) {
            $name = self::featureName($parts[2]);
            $value = $parts[3] ?? null;
            if ($parts[1] === '' && !in_array($name, self::RANGES, true)) {
                return new self($media, $name, self::discrete($name, $value, $media, $source));
            }
            if ($value === null) {
                if ($parts[1] !== '') {
                    throw new InvalidArgumentException("Unsupported CSS media query: {$source}.");
                }

                return new self($media, $name, (self::INTEGERS[$name] ?? 1) !== 0);
            }
            $operator = match ($parts[1]) {
                'min' => '>=',
                'max' => '<=',
                default => '=',
            };

            return new self($media, $name, self::matches(self::compare($name, $value, $media, $source), $operator));
        }

        $parts = array_map('trim', preg_split('/([<>]=?|=)/', $expression, 4, PREG_SPLIT_DELIM_CAPTURE));
        if (count($parts) === 3) {
            [$left, $operator, $right] = $parts;
            $feature = self::featureName($left);
            $reversed = !in_array($feature, self::RANGES, true);
            [$name, $value] = $reversed ? [self::featureName($right), $left] : [$feature, $right];
            $comparison = self::compare($name, $value, $media, $source);

            return new self($media, $name, self::matches($reversed ? -$comparison : $comparison, $operator));
        }
        if (count($parts) === 5 && $parts[1] !== '=' && $parts[1][0] === $parts[3][0]) {
            [$left, $first, $name, $second, $right] = $parts;
            $name = self::featureName($name);
            // A false first comparison can still hide a syntax error in the second.
            $before = -self::compare($name, $left, $media, $source);
            $after = self::compare($name, $right, $media, $source);

            return new self($media, $name, self::matches($before, $first) && self::matches($after, $second));
        }

        throw new InvalidArgumentException("Unsupported CSS media query: {$source}.");
    }

    private static function discrete(string $name, ?string $value, MediaValues $media, string $term): bool
    {
        if ($name === 'grid') {
            // Calculated integers for the grid feature are limited to zero or one. Literal integers must already be in range.
            if ($value !== null && str_contains($value, '(')) {
                return self::integer($value, $media, $term) <= 0;
            }
            if ($value !== null && !preg_match('/\A(?:[+-]?0++|\+?0*+1)\z/', $value)) {
                throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
            }

            return $value !== null && str_ends_with($value, '0');
        }
        [$actual, $allowed] = match ($name) {
            'orientation' => [$media->paper->exactHeightPx->compare($media->paper->exactWidthPx) >= 0 ? 'portrait' : 'landscape', ['portrait', 'landscape']],
            'overflow-block' => ['paged', ['none', 'scroll', 'paged']],
            'overflow-inline' => ['none', ['none', 'scroll']],
            'update' => ['none', ['none', 'slow', 'fast']],
            'scripting' => ['none', ['none', 'initial-only', 'enabled']],
            'pointer', 'any-pointer' => ['none', ['none', 'coarse', 'fine']],
            'hover', 'any-hover' => ['none', ['none', 'hover']],
            // Media Queries Level 5 requires video and graphics to use the same values when the renderer has
            // no separate video plane.
            'color-gamut', 'video-color-gamut' => ['srgb', ['srgb', 'p3', 'rec2020']],
            'dynamic-range', 'video-dynamic-range' => ['standard', ['standard', 'high']],
            'prefers-color-scheme' => ['light', ['light', 'dark']],
            'prefers-contrast' => ['no-preference', ['no-preference', 'less', 'more', 'custom']],
            'prefers-reduced-motion', 'prefers-reduced-transparency', 'prefers-reduced-data'
                => ['no-preference', ['no-preference', 'reduce']],
            'forced-colors' => ['none', ['none', 'active']],
            'inverted-colors' => ['none', ['none', 'inverted']],
            // Printed pages have no scanning process.
            'scan' => [null, ['interlace', 'progressive']],
            default => throw new InvalidArgumentException("Unsupported CSS media query: {$term}."),
        };
        if ($value === null) {
            return $actual !== null && $actual !== 'none' && $actual !== 'no-preference';
        }
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
        }

        return $value === $actual;
    }

    private static function integer(string $value, MediaValues $media, string $term): int
    {
        return CalculationParser::integer($value, $media)
            ?? throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
    }

    private static function compare(string $name, string $value, MediaValues $media, string $term): int
    {
        if (isset(self::INTEGERS[$name])) {
            $limit = preg_match('/\A[+-]?\d++\z/', $value) ? $value : self::integer($value, $media, $term);

            return self::INTEGERS[$name] <=> $limit;
        }
        if ($name === 'resolution') {
            if ($value === 'infinite') {
                return 0;
            }
            // Galley's vector output has infinite resolution. Even a finite resolution that overflows a float is lower.
            if (preg_match('/\A[+-]?(?:\d++(?:\.\d++)?|\.\d++)(?:e[+-]?\d++)?(?:dpi|dpcm|dppx|x)\z/', $value)
                || CalculationParser::media($value, $media) instanceof CalculatedDimension) {
                return 1;
            }
        }
        if ($name === 'aspect-ratio') {
            return AspectRatio::compare($media, $value)
                ?? throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
        }
        if (($name !== 'width' && $name !== 'height') || ($limit = CalculationParser::mediaLength($value, $media)) === null) {
            throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
        }
        // Compare sheet size with a fractional-pixel limit without placing content at that position.
        $actual = $name === 'width' ? $media->paper->exactWidthPx : $media->paper->exactHeightPx;

        return $actual->compare($limit);
    }

    private static function matches(int $comparison, string $operator): bool
    {
        return match ($operator) {
            '<' => $comparison < 0,
            '<=' => $comparison <= 0,
            '>' => $comparison > 0,
            '>=' => $comparison >= 0,
            '=' => $comparison === 0,
            default => throw new LogicException($operator),
        };
    }
}
