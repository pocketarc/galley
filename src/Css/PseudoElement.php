<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;

final readonly class PseudoElement
{
    private function __construct(public string $text, public array $style) {}

    public static function expand(Element $element, array $style): ?self
    {
        $text = self::content($style)?->expand($element);
        if ($text === null) {
            return null;
        }
        unset($style['content'], $style['display']);

        return new self($text, $style);
    }

    public static function content(array $style): ?GeneratedText
    {
        return ($style['display'][1] ?? null) === 'none' ? null : ($style['content'][1] ?? null);
    }
}
