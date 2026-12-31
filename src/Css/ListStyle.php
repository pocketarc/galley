<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ListStyle
{
    private const array INITIAL = [
        'list-style-type' => ListSymbol::Disc,
        'list-style-position' => 'outside',
        'list-style-image' => 'none',
    ];

    public static function parse(string $name, string $value, array $strings, array $styles): array
    {
        if ($name !== 'list-style' && !isset(self::INITIAL[$name])) {
            return [];
        }
        $keyword = strtolower($value);
        if (in_array($keyword, ['initial', 'inherit', 'unset'], true)) {
            $values = $keyword === 'initial' ? self::INITIAL : array_fill_keys(array_keys(self::INITIAL), null);

            return $name === 'list-style' ? $values : [$name => $values[$name]];
        }
        if ($name === 'list-style-position') {
            return in_array($keyword, ['inside', 'outside'], true) ? [$name => $keyword] : [];
        }
        if ($name === 'list-style-image') {
            return $keyword === 'none' ? [$name => 'none'] : [];
        }
        if ($name === 'list-style-type') {
            $type = self::type($value, $strings, $styles);

            return $type === null ? [] : [$name => $type];
        }

        $offset = $none = 0;
        $properties = [];
        while ($offset < strlen($value)) {
            if (!preg_match('/(symbols\([^()]*+\)|\x1f\d+\x1f|[a-z0-9_-]++)\s*/Ai', $value, $token, 0, $offset)) {
                return [];
            }
            $offset += strlen($token[0]);
            $word = strtolower($token[1]);
            $position = $word === 'inside' || $word === 'outside';
            if ($word === 'none') {
                ++$none;
            } elseif ($position && !isset($properties['list-style-position'])) {
                $properties['list-style-position'] = $word;
            } else {
                // A second position keyword names a counter style. Galley uses decimal numbering if that style is undefined.
                $type = self::type($token[1], $strings, $styles) ?? ($position ? CounterStyle::Decimal : null);
                if ($type === null || isset($properties['list-style-type'])) {
                    return [];
                }
                $properties['list-style-type'] = $type;
            }
        }
        // A single `none` sets whichever of the marker type or image is unspecified, or both if neither is specified.
        if ($none > (isset($properties['list-style-type']) ? 1 : 2)) {
            return [];
        }
        if ($none > 0) {
            $properties['list-style-type'] ??= ListSymbol::None;
        }

        return $properties + self::INITIAL;
    }

    private static function type(
        string $value, array $strings, array $styles,
    ): CounterStyle|CounterSymbols|GeneratedText|ListSymbol|null {
        if (preg_match('/\A\x1f(\d+)\x1f\z/', $value, $token)) {
            return isset($strings[$token[1]]) ? GeneratedText::literal($strings[$token[1]]) : null;
        }

        return ListSymbol::tryFrom(strtolower($value)) ?? CounterStyle::resolve($value, $styles, $strings);
    }
}
