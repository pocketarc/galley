<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\Text;

final class Direction
{
    public static function of(Element $element, string $parent): string
    {
        return match (self::declared($element)) {
            'ltr' => 'ltr',
            'rtl' => 'rtl',
            'auto' => self::firstStrong($element) ?? 'ltr',
            default => $parent,
        };
    }

    private static function declared(Element $element): ?string
    {
        if ($element->namespaceURI !== 'http://www.w3.org/1999/xhtml') {
            return null;
        }
        $value = strtolower($element->getAttribute('dir') ?? '');

        if (in_array($value, ['ltr', 'rtl', 'auto'], true)) {
            return $value;
        }

        return $element->localName === 'bdi' ? 'auto' : null;
    }

    private static function firstStrong(Element $element): ?string
    {
        // The first strong directional character determines the direction.
        foreach ($element->childNodes as $node) {
            if ($node instanceof Text) {
                if (preg_match('/(\p{Bidi_Class:L})|[\p{Bidi_Class:R}\p{Bidi_Class:AL}]/u', $node->data, $match)) {
                    return isset($match[1]) ? 'ltr' : 'rtl';
                }
            } elseif ($node instanceof Element && self::declared($node) === null
                && !in_array($node->localName, ['script', 'style', 'textarea'], true)) {
                $direction = self::firstStrong($node);
                if ($direction !== null) {
                    return $direction;
                }
            }
        }

        return null;
    }
}
