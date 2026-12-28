<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\WinAnsi;

final readonly class OverflowMarker
{
    private function __construct(public string $text) {}

    public static function parse(string $value, array $strings): ?self
    {
        if ($value === 'ellipsis') {
            return new self("\x85");
        }
        if (!preg_match('/\A\x1f(\d+)\x1f\z/', $value, $token) || !isset($strings[$token[1]])) {
            return null;
        }

        $text = $strings[$token[1]];
        if (strpbrk($text, "\r\n\f") !== false) {
            // A break next to a zero-width space disappears. Other breaks become a single space, even with white-space: pre.
            $text = preg_replace_callback('/[ \t\r\n\f]++/', static fn (array $run) =>
                strpbrk($run[0], "\r\n\f") === false ? $run[0] : "\n", $text);
            $text = str_replace(["\u{200b}\n", "\n\u{200b}"], "\u{200b}", $text);
        }
        $text = WinAnsi::encode(GeneratedText::normalize($text, collapse: false));

        // Limit work per line. One marker can appear on every line.
        return strlen($text) <= 256 ? new self($text) : null;
    }
}
