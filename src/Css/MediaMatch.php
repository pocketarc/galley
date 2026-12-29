<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

enum MediaMatch
{
    case None;
    case BySize;
    case AnySize;

    public static function evaluate(string $list, Paper $paper, Font $font = Font::Courier): self
    {
        if ($list === '') {
            return self::AnySize;
        }

        $result = self::None;
        foreach (explode(',', strtolower($list)) as $query) {
            $query = trim($query);
            $terms = preg_split('/(?<=[\s)])and\s+/', $query);
            $matches = true;
            $negate = false;
            if (!str_starts_with($query, '(')) {
                $type = trim(array_shift($terms));
                if (!preg_match('/\A(?:(not|only)\s+)?(print|all|screen)\z/', $type, $parts)) {
                    throw new InvalidArgumentException("Unsupported CSS media query: {$query}.");
                }
                $negate = $parts[1] === 'not';
                $matches = $parts[2] !== 'screen';
            }
            foreach ($terms as $term) {
                $matches = self::feature(trim($term), $paper, $font) && $matches;
            }
            if ($matches !== $negate && $result !== self::AnySize) {
                $result = $terms === [] ? self::AnySize : self::BySize;
            }
        }

        return $result;
    }

    public function within(self $outer): self
    {
        if ($outer === self::None || $this === self::None) {
            return self::None;
        }

        return $outer === self::BySize ? self::BySize : $this;
    }

    private static function feature(string $term, Paper $paper, Font $font): bool
    {
        if (preg_match('/\A\(\s*orientation\s*:\s*(portrait|landscape)\s*\)\z/', $term, $parts)) {
            $orientation = $paper->heightPx >= $paper->widthPx ? 'portrait' : 'landscape';

            return $parts[1] === $orientation;
        }
        if (!preg_match('/\A\(\s*(min-|max-)?(width|height)\s*:\s*([^\s()]+)\s*\)\z/', $term, $parts)
            || ($limit = Length::parse($parts[3])?->resolve(font: $font)) === null) {
            throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
        }

        $actual = $parts[2] === 'width' ? $paper->widthPx : $paper->heightPx;

        return match ($parts[1]) {
            'min-' => $actual >= $limit,
            'max-' => $actual <= $limit,
            default => $actual === $limit,
        };
    }
}
