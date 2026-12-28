<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Layout\InlineBox;
use PocketArc\Galley\Layout\InlinePaint;

final readonly class TextDecoration
{
    private const array ERROR_COLORS = ['spelling-error' => 'ff0000', 'grammar-error' => '008000'];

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
        private ComputedLength|string $thickness,
        private ComputedLength|string $offset,
        private string $position,
        public array $active,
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

        $parts = Tokenizer::components($value, 7, paint: true);
        if (!$parts) {
            return [];
        }
        $properties = [];
        $lines = [];
        $previous = null;
        foreach ($parts as $part) {
            if (in_array($part, ['underline', 'overline', 'line-through', 'blink'], true)) {
                // The shorthand accepts line keywords as a single group in any position.
                $property = 'text-decoration-line';
                if (isset($properties[$property]) && ($lines === [] || $previous !== $property || isset($lines[$part]))) {
                    return [];
                }
                $lines[$part] = true;
                $properties[$property] = array_keys($lines);
            } else {
                [$property, $parsed] = match ($part) {
                    'none' => ['text-decoration-line', []],
                    'spelling-error', 'grammar-error' => ['text-decoration-line', [$part]],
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
        $color = Color::paintToken($part);
        if ($color !== null) {
            return ['text-decoration-color', $color];
        }

        return ['text-decoration-thickness', LengthComparison::parse($part, $viewport)];
    }

    public static function forElement(
        string $tag,
        array $style,
        int $size,
        ?self $parent,
        ?InlineBox $box = null,
    ): ?self {
        $lines = $style['text-decoration-line'] ?? match ($tag) {
            'u', 'ins' => ['underline'],
            's', 'del' => ['line-through'],
            default => [],
        };
        $color = $style['text-decoration-color'] ?? Color::CURRENT;
        $lineStyle = $style['text-decoration-style'] ?? 'solid';
        $thickness = $style['text-decoration-thickness'] ?? 'auto';
        $offset = $style['text-underline-offset'] ?? 'inherit';
        $position = $style['text-underline-position'] ?? $parent->position ?? 'auto';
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
        $active = [];
        if ($box === null) {
            foreach ($parent->active ?? [] as $paint) {
                if ($paint->kind !== 'background') {
                    $active[] = $paint->inBlock($size);
                }
            }
        } else {
            $active = $parent->active ?? [];
            if (isset($style['background-color'])) {
                $active[] = new InlinePaint('background', $style['background-color'], $size, $box->rise,
                    subtree: $box->subtree);
            }
        }
        if ($lines === [] && $color === Color::CURRENT && $lineStyle === 'solid'
            && $thickness === 'auto' && $offset === 'auto' && $position === 'auto' && $active === []) {
            return null;
        }
        foreach ($lines as $line) {
            if ($line === 'blink') {
                continue;
            }
            // Under CSS Text Decoration Level 4, other decoration settings are ignored for error marks and
            // remain inheritable by descendants.
            if (isset(self::ERROR_COLORS[$line])) {
                $active[] = new InlinePaint('underline', self::ERROR_COLORS[$line], $size, $box->rise ?? 0,
                    style: 'wavy', subtree: $box?->subtree);
                continue;
            }
            $width = $thickness instanceof ComputedLength ? max(1, $thickness->pixels($size)) : null;
            $top = $line === 'underline' && $offset instanceof ComputedLength ? $offset->pixels($size) : null;
            if ($color === Color::TRANSPARENT) {
                continue;
            }
            $active[] = new InlinePaint($line, Color::resolve($color, $style['color']), $size, $box->rise ?? 0,
                $top, $width, $lineStyle, $box?->subtree,
                $line === 'underline' && $position !== 'left' && $position !== 'right'
                    ? explode(' ', $position, 2)[0] : 'auto');
        }

        return new self($lines, $color, $lineStyle, $thickness, $offset, $position, $active);
    }
}
