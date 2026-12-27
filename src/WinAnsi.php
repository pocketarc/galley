<?php

declare(strict_types=1);

namespace PocketArc\Galley;

final class WinAnsi
{
    private const string EXTRA = '¢£¤¥€‚„…‹‘’“”•–—›«»';
    public const string UNSUPPORTED_TEXT = '/[^\t\n\f\r\x20-\x7e'.self::EXTRA.'\x{00a0}\x{00ad}\x{200b}]/u';
    public const string NONPRINTING = '/[^\x20-\x7e'.self::EXTRA.']/u';

    private const array GLYPHS = [
        '€' => "\x80", '‚' => "\x82", '„' => "\x84", '…' => "\x85", '‹' => "\x8b",
        '‘' => "\x91", '’' => "\x92", '“' => "\x93", '”' => "\x94", '•' => "\x95",
        '–' => "\x96", '—' => "\x97", '›' => "\x9b", '¢' => "\xa2", '£' => "\xa3",
        '¤' => "\xa4", '¥' => "\xa5", '«' => "\xab", '»' => "\xbb",
    ];

    // PDF bookmarks and page labels use PDFDocEncoding. The same characters have different codes in WinAnsi page text.
    private const array DOCUMENT = [
        '€' => "\xa0", '•' => "\x80", '…' => "\x83", '—' => "\x84", '–' => "\x85",
        '‹' => "\x88", '›' => "\x89", '„' => "\x8c", '“' => "\x8d", '”' => "\x8e",
        '‘' => "\x8f", '’' => "\x90", '‚' => "\x91",
    ] + self::GLYPHS;

    // One byte is assigned to each glyph. Line breaks and style changes have the same offsets.
    public static function encode(string $text): string
    {
        return strtr($text, self::GLYPHS);
    }

    public static function decode(string $bytes): string
    {
        return strtr($bytes, array_flip(self::GLYPHS));
    }

    public static function pdfText(string $text): string
    {
        return strtr($text, self::DOCUMENT);
    }
}
