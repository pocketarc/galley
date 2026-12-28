<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\WinAnsi;

final readonly class OverflowMarker
{
    private function __construct(public string $text) {}

    public static function parse(string $value, array $strings): string|self|null
    {
        $offset = 0;
        for ($side = 0; $side < 2; ++$side) {
            if (!preg_match('/(clip\b|ellipsis\b|\x1f(\d++)\x1f)\s*+/A', $value, $token, 0, $offset)) {
                return null;
            }
            $marker = match ($token[1]) {
                'clip' => 'clip',
                'ellipsis' => new self("\x85"),
                default => isset($strings[$token[2]]) ? self::fromString($strings[$token[2]]) : null,
            };
            $offset += strlen($token[0]);
            // Galley supports only horizontal left-to-right layout without scrolling.
            if ($marker === null || $offset === strlen($value)) {
                return $marker;
            }
        }

        return null;
    }

    private static function fromString(string $text): ?self
    {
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
