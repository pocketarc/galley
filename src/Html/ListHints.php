<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use InvalidArgumentException;
use PocketArc\Galley\Css\CounterStyle;
use PocketArc\Galley\Css\CounterSymbols;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\ListSymbol;

final class ListHints
{
    private const array LISTS = ['ol', 'ul', 'menu'];

    public static function forElement(
        Element $element, CounterStyle|CounterSymbols|GeneratedText|ListSymbol $parent, array $styles,
    ): array {
        $item = $element->localName === 'li';
        if ($item && !in_array($element->parentElement?->localName, self::LISTS, true)) {
            throw new InvalidArgumentException('Place each <li> directly inside an <ol>, <ul> or <menu> element.');
        }

        $type = $element->getAttribute('type') ?? '';
        if (!$item && $element->localName !== 'ol') {
            $style = ListSymbol::tryFrom(strtolower($type)) ?? self::bullet($element);

            return ['list-style-type' => [[], $style], 'counter-reset' => [[], [['list-item', 0]]]];
        }
        $style = match ($type) {
            '1' => CounterStyle::Decimal,
            'a' => CounterStyle::resolve('lower-alpha', $styles),
            'A' => CounterStyle::resolve('upper-alpha', $styles),
            'i' => CounterStyle::resolve('lower-roman', $styles),
            'I' => CounterStyle::resolve('upper-roman', $styles),
            default => $item ? (ListSymbol::tryFrom(strtolower($type)) ?? $parent) : CounterStyle::Decimal,
        };
        $hints = ['list-style-type' => [[], $style]];
        $value = self::integer($element->getAttribute($item ? 'value' : 'start'));
        if ($item) {
            if ($value !== null) {
                $hints['counter-set'] = [[], [['list-item', $value]]];
            }
        } elseif ($element->hasAttribute('reversed')) {
            $hints['counter-reset'] = [[], [['list-item', $value === null ? null : $value + 1, true]]];
        } else {
            $hints['counter-reset'] = [[], [['list-item', ($value ?? 1) - 1]]];
        }

        return $hints;
    }

    private static function bullet(Element $list): ListSymbol
    {
        $style = ListSymbol::Disc;
        for ($parent = $list->parentElement; $parent !== null; $parent = $parent->parentElement) {
            if (in_array($parent->localName, self::LISTS, true)) {
                if ($style === ListSymbol::Circle) {
                    return ListSymbol::Square;
                }
                $style = ListSymbol::Circle;
            }
        }

        return $style;
    }

    private static function integer(?string $value): ?int
    {
        if ($value === null || !preg_match('/\A[\x09\x0a\x0c\x0d ]*([+-]?)0*([0-9]++)/', $value, $parts)) {
            return null;
        }
        $number = filter_var($parts[1].$parts[2], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => -2147483647 - 1, 'max_range' => 2147483647],
        ]);
        if ($number === false) {
            throw new InvalidArgumentException('Use an integer from -2147483648 to 2147483647 for the list number.');
        }

        return $number;
    }
}
