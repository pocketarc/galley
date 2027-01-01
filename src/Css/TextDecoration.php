<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Layout\InlineBox;

final readonly class TextDecoration
{
    private const array INITIAL = [
        'text-decoration-line' => [],
        'text-decoration-color' => Color::CURRENT,
        'text-decoration-style' => 'solid',
        'text-decoration-thickness' => 'auto',
    ];

    private function __construct(
        private array $lines,
        private string $color,
        private string $lineStyle,
        private Length|int|string $thickness,
        private SignedLength|int|string $offset,
        private int $blockSizePx,
        public ?DecorationLine $active,
        public ?DecorationLine $background,
        private array $topByKind,
    ) {}

    public static function parse(string $name, string $value, bool $viewport = true): array
    {
        $shorthand = $name === 'text-decoration';
        if (!$shorthand && !isset(self::INITIAL[$name])) {
            return [];
        }
        if (in_array($value, ['initial', 'unset', 'inherit'], true)) {
            $values = $value === 'inherit' ? array_fill_keys(array_keys(self::INITIAL), 'inherit') : self::INITIAL;

            return $shorthand ? $values : [$name => $values[$name]];
        }

        $parts = preg_split('/\([^()]*+\)(*SKIP)(*F)|\s+|(?=#)|(?<=\))/', $value, 8, PREG_SPLIT_NO_EMPTY);
        if (!$parts || count($parts) > 7) {
            return [];
        }
        $properties = [];
        $lines = [];
        $previous = null;
        foreach ($parts as $part) {
            if (in_array($part, ['none', 'underline', 'overline', 'line-through', 'blink'], true)) {
                // The shorthand accepts line keywords as a single group in any position.
                $property = 'text-decoration-line';
                if ($lines !== [] && ($previous !== $property || $part === 'none' || isset($lines['none']) || isset($lines[$part]))) {
                    return [];
                }
                $lines[$part] = true;
                $properties[$property] = $part === 'none' ? [] : array_keys($lines);
            } else {
                [$property, $parsed] = match ($part) {
                    'solid', 'double', 'dashed', 'dotted', 'wavy' => ['text-decoration-style', $part],
                    'auto', 'from-font' => ['text-decoration-thickness', $part],
                    default => self::colorOrThickness($part, $viewport),
                };
                if ($parsed === null || isset($properties[$property])) {
                    return [];
                }
                $properties[$property] = $parsed;
            }
            if (!$shorthand && $property !== $name) {
                return [];
            }
            $previous = $property;
        }

        return $shorthand ? $properties + self::INITIAL : $properties;
    }

    private static function colorOrThickness(string $part, bool $viewport): array
    {
        $color = Color::parsePaint($part);
        if ($color !== null) {
            return ['text-decoration-color', $color];
        }
        $length = str_starts_with($part, '+') ? substr($part, 1) : $part;

        return ['text-decoration-thickness', Length::parse($length, percentage: true, viewport: $viewport)];
    }

    public static function forElement(
        string $tag,
        array $style,
        TextAlignment $alignment,
        ?self $parent,
        ?InlineBox $box = null,
    ): ?self {
        $size = $alignment->font->sizePx;
        $lines = $style['text-decoration-line'] ?? match ($tag) {
            'u', 'ins' => ['underline'],
            's', 'del' => ['line-through'],
            default => [],
        };
        $color = $style['text-decoration-color'] ?? Color::CURRENT;
        $lineStyle = $style['text-decoration-style'] ?? 'solid';
        $thickness = $style['text-decoration-thickness'] ?? 'auto';
        $offset = $style['text-underline-offset'] ?? 'inherit';
        if ($lines === 'inherit') {
            $lines = $parent->lines ?? [];
        }
        if ($color === 'inherit') {
            $color = $parent->color ?? Color::CURRENT;
        }
        if ($lineStyle === 'inherit') {
            $lineStyle = $parent->lineStyle ?? 'solid';
        }
        if ($thickness === 'inherit') {
            $thickness = $parent->thickness ?? 'auto';
        }
        if ($offset === 'inherit') {
            $offset = $parent->offset ?? 'auto';
        }
        // Decorations propagate independently of inheritance (CSS Text Decoration Level 3, §2).
        $active = $parent?->active;
        $inline = $box !== null;
        $risePx = $box->rise ?? 0;
        // With negative letter spacing, a child's background can cover an earlier sibling
        // even when it matches the parent's background.
        $canOverlap = $inline && $alignment->letterSpacingAt($size) < 0;
        $background = $inline ? $parent?->background : null;
        if ($inline && isset($style['background-color'])) {
            $fill = $style['background-color'];
            if ($canOverlap || $background === null || $background->color !== $fill
                || $background->inlineSizePx !== $size || $background->risePx !== $risePx) {
                $background = new DecorationLine('background', $fill, null, null, $size, $risePx, $background);
            }
        }
        if ($lines === [] && $color === Color::CURRENT && $lineStyle === 'solid'
            && $thickness === 'auto' && $offset === 'auto' && $active === null && $background === null) {
            return null;
        }
        $blockSizePx = $inline ? ($parent->blockSizePx ?? $size) : $size;
        $topByKind = $parent->topByKind ?? [];
        // Dashes start at each element's left edge, and each row of dots is centered in the available width.
        // Only after layout can the renderer check whether two nested patterns cover the same area.
        $canReuseLine = !$canOverlap && ($lineStyle === 'solid' || $lineStyle === 'double');
        foreach ($lines as $line) {
            if ($line === 'blink') {
                continue;
            }
            $lineColor = Color::resolve($color, $style['color']);
            $width = $thickness instanceof Length ? $thickness->resolve(percentOf: $size) : $thickness;
            $thicknessPx = is_int($width) ? max(1, $width) : null;
            $offsetPx = null;
            if ($line === 'underline' && $offset !== 'auto') {
                $offsetPx = $offset instanceof SignedLength ? $offset->resolvePercentage($size) : $offset;
            }
            if ($lineColor === Color::TRANSPARENT) {
                continue;
            }
            $previous = $topByKind[$line] ?? null;
            if ($canReuseLine && $previous?->color === $lineColor && $previous->risePx === $risePx
                && $previous->style === $lineStyle
                && $previous->thicknessPx === $thicknessPx && $previous->offsetPx === $offsetPx
                && (($previous->inlineSizePx ?? $blockSizePx) === $size
                    || ($thicknessPx !== null && $offsetPx !== null))) {
                continue;
            }
            $active = new DecorationLine($line, $lineColor, $offsetPx, $thicknessPx,
                $inline ? $size : null, $risePx, $active, $lineStyle);
            $topByKind[$line] = $active;
        }

        return new self($lines, $color, $lineStyle, $thickness, $offset, $blockSizePx, $active, $background, $topByKind);
    }
}
