<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ListStyle
{
    private const string COMPONENT = '/(*UTF)(symbols\([^()]*+\)|\x1f\d+\x1f|'.Tokenizer::ESCAPABLE_IDENTIFIER.')\s*/Air';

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
        $keyword = strtolower(Tokenizer::identifierValue($value, $strings));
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
            $type = self::type($value, $keyword, $strings, $styles);

            return $type === null ? [] : [$name => $type];
        }

        $offset = $none = 0;
        $properties = [];
        while ($offset < strlen($value)) {
            if (!preg_match(self::COMPONENT, $value, $token, 0, $offset)) {
                return [];
            }
            $offset += strlen($token[0]);
            $word = strtolower(Tokenizer::identifierValue($token[1], $strings));
            if ($word === 'none') {
                ++$none;
            } elseif (!isset($properties['list-style-position']) && ($word === 'inside' || $word === 'outside')) {
                $properties['list-style-position'] = $word;
            } else {
                $type = self::type($token[1], $word, $strings, $styles);
                if ($type === null || isset($properties['list-style-type'])) {
                    return [];
                }
                $properties['list-style-type'] = $type;
            }
        }
        // A single `none` sets the missing marker type or image, or both if neither is specified.
        if ($none > (isset($properties['list-style-type']) ? 1 : 2)) {
            return [];
        }
        if ($none > 0) {
            $properties['list-style-type'] ??= ListSymbol::None;
        }

        return $properties + self::INITIAL;
    }

    private static function type(
        string $value, string $keyword, array $strings, array $styles,
    ): CounterStyle|CounterSymbols|ListSymbol|string|null {
        if (preg_match('/\A\x1f(\d+)\x1f\z/', $value, $token)) {
            return $strings[$token[1]] ?? null;
        }

        return ListSymbol::tryFrom($keyword) ?? CounterStyle::resolve($value, $styles, $strings);
    }
}
