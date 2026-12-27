<?php

declare(strict_types=1);

namespace PocketArc\Galley;

final class WinAnsi
{
    public const string UNSUPPORTED_TEXT = '/[^\t\n\f\r\x20-\x7e¢£¤¥€\x{00a0}\x{00ad}\x{200b}]/u';
    public const string NONPRINTING = '/[^\x20-\x7e¢£¤¥€]/u';

    private const array SIGNS = ['€' => "\x80", '¢' => "\xa2", '£' => "\xa3", '¤' => "\xa4", '¥' => "\xa5"];

    // One byte is assigned to each glyph. Line breaks and style changes have the same offsets.
    public static function encode(string $text): string
    {
        return strtr($text, self::SIGNS);
    }

    public static function decode(string $bytes): string
    {
        return strtr($bytes, array_flip(self::SIGNS));
    }

    public static function pdfText(string $text): string
    {
        // In bookmarks and page labels, the euro sign is encoded as 0xA0 in PDFDocEncoding.
        // In page text, it is encoded as 0x80 in WinAnsiEncoding.
        return str_replace("\x80", "\xa0", self::encode($text));
    }
}
