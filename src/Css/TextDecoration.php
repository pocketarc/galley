<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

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
        public ?DecorationLine $active,
    ) {}

    public static function parse(string $name, string $value): array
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
                $property = match ($part) {
                    'solid' => 'text-decoration-style',
                    'auto' => 'text-decoration-thickness',
                    default => 'text-decoration-color',
                };
                $parsed = $property === 'text-decoration-color' ? Color::parse($part) : $part;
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

    public static function forElement(string $tag, array $style, string $textColor, ?self $parent): ?self
    {
        $lines = $style['text-decoration-line'][1] ?? match ($tag) {
            'u', 'ins' => ['underline'],
            's', 'del' => ['line-through'],
            default => [],
        };
        $color = $style['text-decoration-color'][1] ?? Color::CURRENT;
        if ($lines === 'inherit') {
            $lines = $parent->lines ?? [];
        }
        if ($color === 'inherit') {
            $color = $parent->color ?? Color::CURRENT;
        }
        // Decorations propagate independently of inheritance (CSS Text Decoration Level 3, §2).
        $active = $parent?->active;
        if ($lines === [] && $color === Color::CURRENT && $active === null) {
            return null;
        }
        foreach ($lines as $line) {
            if ($line !== 'blink') {
                $active = new DecorationLine($line, Color::resolve($color, $textColor), $active);
            }
        }

        return new self($lines, $color, $active);
    }
}
