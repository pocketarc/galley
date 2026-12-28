<?php

declare(strict_types=1);

namespace PocketArc\Galley;

final class WinAnsi
{
    private const string EXTRA = '¡-¬®-ÿŠŒŽŸšœžƒ€‚„…†‡ˆ‰‹‘’“”•–—˜™›';
    public const string UNSUPPORTED_TEXT = '/[^\t\n\f\r\x20-\x7e'.self::EXTRA.'\x{00a0}\x{00ad}\x{200b}]/u';
    public const string NONPRINTING = '/[^\x20-\x7e'.self::EXTRA.']/u';

    // Use one byte per glyph for case changes to preserve the PDF mapping from displayed letters to source text.
    public const string UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
        ."\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf"
        ."\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd8\xd9\xda\xdb\xdc\xdd\xde\x8a\x8c\x8e\x9f";
    public const string LOWER = 'abcdefghijklmnopqrstuvwxyz'
        ."\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef"
        ."\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf8\xf9\xfa\xfb\xfc\xfd\xfe\x9a\x9c\x9e\xff";

    public const string OTHER_LOWER = "\x83\xb5\xdf";

    // The 58 pairs are a fixed WinAnsi table selected from UnicodeData.txt so unsupported pairs remain unchanged.
    private const array ACCENTS = [
        "A\u{0300}" => 'À', "A\u{0301}" => 'Á', "A\u{0302}" => 'Â', "A\u{0303}" => 'Ã',
        "A\u{0308}" => 'Ä', "A\u{030A}" => 'Å', "C\u{0327}" => 'Ç', "E\u{0300}" => 'È',
        "E\u{0301}" => 'É', "E\u{0302}" => 'Ê', "E\u{0308}" => 'Ë', "I\u{0300}" => 'Ì',
        "I\u{0301}" => 'Í', "I\u{0302}" => 'Î', "I\u{0308}" => 'Ï', "N\u{0303}" => 'Ñ',
        "O\u{0300}" => 'Ò', "O\u{0301}" => 'Ó', "O\u{0302}" => 'Ô', "O\u{0303}" => 'Õ',
        "O\u{0308}" => 'Ö', "U\u{0300}" => 'Ù', "U\u{0301}" => 'Ú', "U\u{0302}" => 'Û',
        "U\u{0308}" => 'Ü', "Y\u{0301}" => 'Ý', "a\u{0300}" => 'à', "a\u{0301}" => 'á',
        "a\u{0302}" => 'â', "a\u{0303}" => 'ã', "a\u{0308}" => 'ä', "a\u{030A}" => 'å',
        "c\u{0327}" => 'ç', "e\u{0300}" => 'è', "e\u{0301}" => 'é', "e\u{0302}" => 'ê',
        "e\u{0308}" => 'ë', "i\u{0300}" => 'ì', "i\u{0301}" => 'í', "i\u{0302}" => 'î',
        "i\u{0308}" => 'ï', "n\u{0303}" => 'ñ', "o\u{0300}" => 'ò', "o\u{0301}" => 'ó',
        "o\u{0302}" => 'ô', "o\u{0303}" => 'õ', "o\u{0308}" => 'ö', "u\u{0300}" => 'ù',
        "u\u{0301}" => 'ú', "u\u{0302}" => 'û', "u\u{0308}" => 'ü', "y\u{0301}" => 'ý',
        "y\u{0308}" => 'ÿ', "S\u{030C}" => 'Š', "s\u{030C}" => 'š', "Y\u{0308}" => 'Ÿ',
        "Z\u{030C}" => 'Ž', "z\u{030C}" => 'ž',
    ];

    private const array GLYPHS = [
        '€' => "\x80", '‚' => "\x82", 'ƒ' => "\x83", '„' => "\x84", '…' => "\x85", '†' => "\x86",
        '‡' => "\x87", 'ˆ' => "\x88", '‰' => "\x89", 'Š' => "\x8a", '‹' => "\x8b",
        'Œ' => "\x8c", 'Ž' => "\x8e", '‘' => "\x91", '’' => "\x92", '“' => "\x93",
        '”' => "\x94", '•' => "\x95", '–' => "\x96", '—' => "\x97", '˜' => "\x98",
        '™' => "\x99", 'š' => "\x9a", '›' => "\x9b", 'œ' => "\x9c", 'ž' => "\x9e",
        'Ÿ' => "\x9f", '¡' => "\xa1", '¢' => "\xa2", '£' => "\xa3", '¤' => "\xa4",
        '¥' => "\xa5", '¦' => "\xa6", '§' => "\xa7", '¨' => "\xa8", '©' => "\xa9",
        'ª' => "\xaa", '«' => "\xab", '¬' => "\xac", '®' => "\xae", '¯' => "\xaf",
        '°' => "\xb0", '±' => "\xb1", '²' => "\xb2", '³' => "\xb3", '´' => "\xb4", 'µ' => "\xb5",
        '¶' => "\xb6", '·' => "\xb7", '¸' => "\xb8", '¹' => "\xb9", 'º' => "\xba",
        '»' => "\xbb", '¼' => "\xbc", '½' => "\xbd", '¾' => "\xbe", '¿' => "\xbf",
        'À' => "\xc0", 'Á' => "\xc1", 'Â' => "\xc2", 'Ã' => "\xc3", 'Ä' => "\xc4",
        'Å' => "\xc5", 'Æ' => "\xc6", 'Ç' => "\xc7", 'È' => "\xc8", 'É' => "\xc9",
        'Ê' => "\xca", 'Ë' => "\xcb", 'Ì' => "\xcc", 'Í' => "\xcd", 'Î' => "\xce",
        'Ï' => "\xcf", 'Ð' => "\xd0", 'Ñ' => "\xd1", 'Ò' => "\xd2", 'Ó' => "\xd3",
        'Ô' => "\xd4", 'Õ' => "\xd5", 'Ö' => "\xd6", '×' => "\xd7", 'Ø' => "\xd8",
        'Ù' => "\xd9", 'Ú' => "\xda", 'Û' => "\xdb", 'Ü' => "\xdc", 'Ý' => "\xdd",
        'Þ' => "\xde", 'ß' => "\xdf", 'à' => "\xe0", 'á' => "\xe1", 'â' => "\xe2", 'ã' => "\xe3",
        'ä' => "\xe4", 'å' => "\xe5", 'æ' => "\xe6", 'ç' => "\xe7", 'è' => "\xe8",
        'é' => "\xe9", 'ê' => "\xea", 'ë' => "\xeb", 'ì' => "\xec", 'í' => "\xed",
        'î' => "\xee", 'ï' => "\xef", 'ð' => "\xf0", 'ñ' => "\xf1", 'ò' => "\xf2",
        'ó' => "\xf3", 'ô' => "\xf4", 'õ' => "\xf5", 'ö' => "\xf6", '÷' => "\xf7",
        'ø' => "\xf8", 'ù' => "\xf9", 'ú' => "\xfa", 'û' => "\xfb", 'ü' => "\xfc",
        'ý' => "\xfd", 'þ' => "\xfe", 'ÿ' => "\xff",
    ];

    // PDF bookmarks and page labels use PDFDocEncoding. The same characters have different codes in WinAnsi page text.
    private const array DOCUMENT = [
        'ˆ' => "\x1a", '˜' => "\x1f", '†' => "\x81", '‡' => "\x82", '‰' => "\x8b", '™' => "\x92",
        '€' => "\xa0", '•' => "\x80", 'ƒ' => "\x86", '…' => "\x83", '—' => "\x84", '–' => "\x85",
        '‹' => "\x88", '›' => "\x89", '„' => "\x8c", '“' => "\x8d", '”' => "\x8e",
        '‘' => "\x8f", '’' => "\x90", '‚' => "\x91",
        'Œ' => "\x96", 'Š' => "\x97", 'Ÿ' => "\x98", 'Ž' => "\x99",
        'œ' => "\x9c", 'š' => "\x9d", 'ž' => "\x9e",
    ] + self::GLYPHS;

    private const array TEXT = self::GLYPHS + ["\u{00a0}" => "\xa0"];

    public static function compose(string $text): string
    {
        // The `CC` check is a fast path because supported WinAnsi combining marks start with that UTF-8 byte.
        return str_contains($text, "\xcc") ? strtr($text, self::ACCENTS) : $text;
    }

    // One byte is assigned to each glyph. Line breaks and style changes have the same offsets.
    public static function encode(string $text): string
    {
        return strtr($text, self::TEXT);
    }

    public static function decode(string $bytes): string
    {
        static $characters = array_flip(self::TEXT);

        return strtr($bytes, $characters);
    }

    public static function pdfText(string $text): string
    {
        return strtr($text, self::DOCUMENT);
    }

    public static function labelHex(string $bytes): string
    {
        // Some PDF readers recognize UTF-8 and both UTF-16 byte-order marks.
        if (!str_starts_with($bytes, "\xfe\xff") && !str_starts_with($bytes, "\xff\xfe")
            && !str_starts_with($bytes, "\xef\xbb\xbf")) {
            return bin2hex($bytes);
        }

        $limit = intdiv(PdfWriter::MAX_STRING_BYTES - 2, 2);
        if (strlen($bytes) > $limit) {
            $bytes = substr($bytes, 0, $limit - 3).'...';
        }

        $unicode = [
            0x1a => 0x02c6, 0x1f => 0x02dc, 0x81 => 0x2020, 0x82 => 0x2021, 0x8b => 0x2030, 0x92 => 0x2122,
            0x80 => 0x2022, 0x83 => 0x2026, 0x84 => 0x2014, 0x85 => 0x2013, 0x86 => 0x0192,
            0x88 => 0x2039, 0x89 => 0x203a, 0x8c => 0x201e, 0x8d => 0x201c, 0x8e => 0x201d,
            0x8f => 0x2018, 0x90 => 0x2019, 0x91 => 0x201a, 0x96 => 0x0152, 0x97 => 0x0160,
            0x98 => 0x0178, 0x99 => 0x017d, 0x9c => 0x0153, 0x9d => 0x0161, 0x9e => 0x017e, 0xa0 => 0x20ac,
        ];
        $result = "\xfe\xff";
        for ($i = 0; $i < strlen($bytes); ++$i) {
            $code = ord($bytes[$i]);
            $result .= pack('n', $unicode[$code] ?? $code);
        }

        return bin2hex($result);
    }
}
