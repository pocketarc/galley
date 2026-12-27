<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;

final readonly class LocalLink
{
    public function matches(Element $element): bool
    {
        $href = $element->getAttribute('href');

        return $href !== null && self::fragment($href) !== null;
    }

    public static function fragment(string $url): ?string
    {
        $url = str_replace(["\t", "\r", "\n"], '', trim($url, "\x00..\x20"));
        // Galley receives HTML without a base URL.
        if ($url === '') {
            return '';
        }

        return str_starts_with($url, '#') ? substr($url, 1) : null;
    }
}
