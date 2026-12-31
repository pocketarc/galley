<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;

final readonly class PseudoElement
{
    private function __construct(
        public string $text,
        public array $style,
        public Element $origin,
        public array $markerRules,
    ) {}

    public static function expand(Element $element, array $style, array $markerRules = []): ?self
    {
        $text = self::content($element, $style)?->expand($element);
        if ($text === null) {
            return null;
        }
        unset($style['content'], $style['quotes'],
            $style['counter-reset'], $style['counter-increment'], $style['counter-set']);

        return new self($text, $style, $element, $markerRules);
    }

    public static function content(Element $element, array $style): ?GeneratedText
    {
        $content = $style['content'][1] ?? null;

        return ($style['display'][1] ?? null) !== 'none' && $content instanceof GeneratedText
            && $content->hasRequiredAttributes($element) ? $content : null;
    }
}
