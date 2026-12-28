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

    public static function target(string $url, Stylesheet $styles): ?Element
    {
        $fragment = self::fragment($url);
        if ($fragment === null || $fragment === '') {
            return null;
        }

        // Literal anchor names take precedence over percent-decoded IDs.
        $fragment = preg_replace_callback('/[\x00-\x20"\x3c\x3e\x60\x7f-\xff]/',
            static fn (array $match) => rawurlencode($match[0]), $fragment);
        $target = $styles->fragmentTarget($fragment);
        if ($target === null && str_contains($fragment, '%')) {
            $target = $styles->fragmentTarget(rawurldecode($fragment));
        }

        return $target;
    }

    public static function fallsBackToTop(string $url): bool
    {
        $url = self::normalize($url);

        return $url === '#' || (str_starts_with($url, '#') && strcasecmp(rawurldecode(substr($url, 1)), 'top') === 0);
    }

    public static function fragment(string $url): ?string
    {
        $url = self::normalize($url);
        // Galley receives HTML without a base URL.
        if ($url === '') {
            return '';
        }

        return str_starts_with($url, '#') ? substr($url, 1) : null;
    }

    private static function normalize(string $url): string
    {
        return str_replace(["\t", "\r", "\n"], '', trim($url, "\x00..\x20"));
    }
}
