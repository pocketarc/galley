<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\PdfWriter;

final class PdfTextStringTest extends TestCase
{
    public function testPrintableAsciiKeepsItsOriginalBytes(): void
    {
        $text = implode('', range(' ', '~'));
        self::assertSame(bin2hex($text), PdfWriter::encodeTextString('Title', $text));
        self::assertSame('', PdfWriter::encodeTextString('Alt', ''));
    }

    #[TestWith(["A\tB", '004100090042'])]
    #[TestWith(["\x7f\u{80}\u{7ff}\u{800}", '007f008007ff0800'])]
    #[TestWith(["\u{d7ff}\u{e000}\u{ffff}", 'd7ffe000ffff'])]
    #[TestWith(["\u{10000}\u{103ff}\u{10400}", 'd800dc00d800dfffd801dc00'])]
    #[TestWith(["\u{10ffff}", 'dbffdfff'])]
    #[TestWith(["\u{feff}A", 'feff0041'])]
    #[TestWith(["e\u{301}é", '0065030100e9'])]
    #[TestWith(['Café 🌱', '00430061006600e90020d83cdf31'])]
    public function testUnicodeStringsStartWithTheByteOrderMark(string $input, string $units): void
    {
        self::assertSame('feff'.$units, PdfWriter::encodeTextString('Title', $input));
    }

    #[TestWith(["\x80"])]
    #[TestWith(["\xc0\x80"])]
    #[TestWith(["\xc2"])]
    #[TestWith(["\xe0\x80\x80"])]
    #[TestWith(["\xed\xa0\x80"])]
    #[TestWith(["\xf4\x90\x80\x80"])]
    #[TestWith(["🌱\xf0\x90\x80"])]
    public function testInvalidUtf8IsRejectedBeforeConversion(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        PdfWriter::encodeTextString('Title', $value);
    }

    public function testUnicodeFieldsMatchTheReferenceEncoding(): void
    {
        $value = '';
        for ($code = 0; $code <= 0x10ffff; $code += 257) {
            if ($code < 0xd800 || $code > 0xdfff) {
                $value .= mb_chr($code, 'UTF-8');
            }
        }
        $bytes = "\xfe\xff".mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
        self::assertSame(bin2hex($bytes), PdfWriter::encodeTextString('Title', $value));
    }

    #[TestWith(['東', 32766])]
    #[TestWith(['🌱', 16383])]
    public function testTheLongestUnicodeFieldFitsWithItsByteOrderMark(string $character, int $count): void
    {
        $text = str_repeat($character, $count);
        $hex = PdfWriter::encodeTextString('Alt', $text);
        self::assertSame(65534 * 2, strlen($hex));
        self::assertSame('feff'.bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), $hex);
    }

    #[TestWith(['Title'])]
    #[TestWith(['Alt'])]
    #[TestWith(['Dests'])]
    public function testTheNextCharacterExceedsTheFieldLimit(string $field): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($field === 'Dests' ? 'destination name' : $field);
        PdfWriter::encodeTextString($field, str_repeat('🌱', 16383).'A');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAllThreeKindsOfPdfTextPreserveUnicode(bool $compress): void
    {
        $html = '<title>A🌱</title><a href="#東京" aria-label="東京🌱">Go</a><p id="東京">One</p>';
        $pdf = Pdf::html($html, internalLinks: true, namedDestinations: ['東京'], compress: $compress)->output();
        self::assertStringContainsString('/Title <feff0041d83cdf31>', $pdf);
        self::assertStringContainsString('/Names [<feff67714eac> ', $pdf);
        self::assertMatchesRegularExpression('~\d+ 0 obj\n<feff67714eacd83cdf31>\nendobj~', $pdf);
    }

    public function testDifferentSpellingsKeepSeparateDestinations(): void
    {
        $html = '<p id="e&#x301;">First</p><p id="é">Second</p>';
        $pdf = Pdf::html($html, namedDestinations: ['é', "e\u{301}"])->output();
        self::assertMatchesRegularExpression('~/Names \[<feff00650301> \d+ 0 R <feff00e9> \d+ 0 R\]~', $pdf);
    }
}
