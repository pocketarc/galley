<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextJustifyTest extends TestCase
{
    public function testUpstreamValuesControlThePositionsOfWordsAndCharacters(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/parsing/text-justify-valid.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_value\("text-justify", "([^"]+)"/', $html, $matches);
        $positions = [
            'auto' => [0, 84, 0],
            'none' => [42, 0, 0],
            'inter-word' => [0, 84, 0],
            'inter-character' => [0, 0, 42],
        ];
        self::assertEqualsCanonicalizing(array_keys($positions), $matches[1]);
        foreach ($matches[1] as $method) {
            $input = '<html style="font-size:20px"><p style="text-align:justify-all; text-justify:'.$method.'">A B</p>';
            [[$line]] = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(120, 25, 0))));
            self::assertSame('A B', $line->text);
            self::assertEquals($positions[$method], [$line->leftPx, $line->wordSpacingPx, $line->letterSpacingPx], $method);
        }
    }

    public function testUpstreamInvalidValuesAreRejectedEvenInInactiveRules(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/parsing/text-justify-invalid.html');
        self::assertIsString($html);
        preg_match_all('/test_invalid_value\("text-justify", "([^"]+)"/', $html, $matches);
        self::assertCount(3, $matches[1]);
        foreach ($matches[1] as $value) {
            $css = 'text-justify:'.$value;
            try {
                Pdf::html('<style media="screen">p {'.$css.'}</style><p>A B</p>');
                self::fail($css);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
    }

    public function testCharacterSpacingStopsBeforeTheLastGlyphAndTheExtractionSpace(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/justify-characters-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame(['ABC', 'X'], array_column($pages[0], 'text'));
        self::assertEquals([12, 66], array_column($pages[0], 'leftPx'));
        self::assertEquals([42, 0], array_column($pages[0], 'letterSpacingPx'));
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertStringContainsString("31.500000 Tc <4142> Tj\n0 Tc\n<4320> Tj\n", $bytes);
        self::assertSame(2, substr_count($bytes, ' Tc'));
        self::assertStringNotContainsString(' Tw', $bytes);
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $text);
        self::assertSame('ABC X', hex2bin(implode('', $text[1])));
    }

    public function testCharacterSpacingContinuesAcrossPdfStringsUntilTheLastGlyph(): void
    {
        $text = str_repeat('i', 65535).'AB';
        $html = '<html style="font-size:1px"><p style="text-align:justify-all; text-justify:inter-character">'
            .$text.'<br>X</p>';
        $pdf = Pdf::html($html, new Paper(19200, 100, 0), Font::TimesRoman)->output();
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf, $matches);
        self::assertSame([65535, 1, 2, 1], array_map('strlen', array_map('hex2bin', $matches[1])));
        self::assertSame($text.' X', hex2bin(implode('', $matches[1])));
        self::assertStringContainsString("> Tj\n<41> Tj\n0 Tc\n<4220> Tj\n", $pdf);
        self::assertSame(2, substr_count($pdf, ' Tc'));
    }

    public function testTheJustificationMethodCascadesIndependentlyOfTheAlignmentShorthand(): void
    {
        $html = '<style>html {font-size:20px; text-justify:INTER-CHARACTER} body {text-align:justify-all}'
            .'p {text-justify:distribute !important}</style><div>A B'
            .'<section style="text-justify:none">A B<p style="text-justify:auto">A B</p></section>'
            .'<section style="text-justify:auto">A B</section><div style="text-align:right">A B</div>'
            .'<div style="text-align:justify-all">A B</div></div>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(120, 150, 0))));
        self::assertEquals([0, 42, 0, 0, 84, 0], array_column($lines, 'leftPx'));
        self::assertEquals([42, 0, 42, 0, 0, 42], array_column($lines, 'letterSpacingPx'));
        self::assertEquals([0, 0, 0, 84, 0, 0], array_column($lines, 'wordSpacingPx'));
        self::assertSame(Pdf::html(str_replace('distribute', 'inter-character', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['auto', 0, 0])]
    #[TestWith(['end', 60, 36])]
    #[TestWith(['center', 30, 18])]
    #[TestWith(['justify', 30, 18])]
    public function testWrappedWordsWithNoGapsUseTheLastLineAlignment(string $last, int $firstX, int $lastX): void
    {
        $html = '<style>html {font-size:20px} p {text-align:justify; text-align-last:'.$last.'}</style><p>Order receipt</p>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(120, 50, 0))));
        self::assertSame(['Order', 'receipt'], array_column($lines, 'text'));
        self::assertEquals([$firstX, $lastX], array_column($lines, 'leftPx'));
        self::assertEquals([0, 0], array_column($lines, 'wordSpacingPx'));
    }

    public function testNoneDisablesStretchingEvenWhenWrappedLinesContainSpaces(): void
    {
        $html = '<style>html {font-size:20px} body {text-justify:none; text-align:justify; text-align-last:end}</style>'
            .'<p>A B C Order 17</p><p style="text-align:justify-all">A B C Order 17</p>';
        $paper = new Paper(120, 100, 0);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, $paper)));
        self::assertSame(['A B C', 'Order 17', 'A B C', 'Order 17'], array_column($lines, 'text'));
        self::assertEquals([60, 24, 30, 12], array_column($lines, 'leftPx'));
        $bytes = Pdf::html($html, $paper)->output();
        self::assertStringNotContainsString(' Tc', $bytes);
        self::assertStringNotContainsString(' Tw', $bytes);
    }

    public function testTimesRomanIncludesSpacesAndPunctuationAcrossSpanBoundaries(): void
    {
        $html = '<html style="font-size:20px"><body style="text-align-last:justify; text-justify:inter-character">'
            .'W<span>i</span>   ii<br>W<br><br>Wi.ii</body></html>';
        $paper = new Paper(50, 100, 0);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, $paper, Font::TimesRoman)));
        self::assertSame(['Wi ii', 'W', '', 'Wi.ii'], array_column($lines, 'text'));
        self::assertEqualsWithDelta([0, 15.56, 25, 0], array_column($lines, 'leftPx'), 0.000001);
        self::assertEqualsWithDelta([2.36, 0, 0, 2.36], array_column($lines, 'letterSpacingPx'), 0.000001);
        $bytes = Pdf::html($html, $paper, Font::TimesRoman)->output();
        self::assertSame(2, substr_count($bytes, '1.770000 Tc '));
        self::assertStringContainsString("1.770000 Tc <57692e69> Tj\n0 Tc\n<69> Tj\n", $bytes);
    }

    public function testAParagraphUsesTheNewPageWidthToSpaceCharacters(): void
    {
        $html = '<style>@page {size:240px 75px; margin:0 12px} @page :first {size:144px 25px}'
            .'html {font-size:20px} div {text-align:justify; text-align-last:center; text-justify:inter-character}</style>'
            .'<div><p>A B C Order 17 paid in full<br>Thank you</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['A B C'], array_column($pages[0], 'text'));
        self::assertSame(['Order 17 paid in', 'full', 'Thank you'], array_column($pages[1], 'text'));
        $lines = array_merge(...$pages);
        self::assertEquals([12, 12, 96, 66], array_column($lines, 'leftPx'));
        self::assertEquals([15, 1.6, 0, 0], array_column($lines, 'letterSpacingPx'));
        self::assertEquals([0, 0, 0, 0], array_column($lines, 'wordSpacingPx'));
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }
}
