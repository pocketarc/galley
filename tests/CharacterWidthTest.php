<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class CharacterWidthTest extends PaginationTestCase
{
    public function testUpstreamMonospaceLineBreaksFromThreeToNinetyNineColumns(): void
    {
        $html = $this->upstream('line-break-ch-unit');
        self::assertSame(1, preg_match('/font-size: \d+px;\s+line-height: \d+;/', $html, $metrics));
        self::assertSame(2, substr_count($html, 'for (let i = 3; i < 100; i++)'));
        self::assertSame(2, substr_count($html, 'element.style.width = `${i}ch`;'));
        self::assertSame(2, preg_match_all('/repeat\(i - (\d+)\)/', $html, $offsets));
        self::assertSame(['2', '1'], $offsets[1]);
        self::assertSame(2, preg_match_all('/element.offsetHeight, (\d+),/', $html, $heights));
        self::assertSame(['10', '20'], $heights[1]);

        $paper = new Paper(600, 30, 0);
        foreach ($offsets[1] as $index => $offset) {
            for ($columns = 3; $columns < 100; ++$columns) {
                $digits = str_repeat('0', $columns - intval($offset));
                $input = '<style>html {'.$metrics[0].'} div {width:'.$columns.'ch; background:green}</style>'
                    .'<div>0 '.$digits.'</div>';
                $pages = iterator_to_array(TextLayout::pages(Flow::read($input, $paper)));
                self::assertCount(1, $pages);
                self::assertEquals(new Rectangle('008000', 0, 0, $columns * 6, intval($heights[1][$index])), $pages[0][0]);
                self::assertSame($index === 0 ? ['0 '.$digits] : ['0', $digits], array_column($pages[0], 'text'));
            }
        }
    }

    #[TestWith([Font::Courier, 48])]
    #[TestWith([Font::TimesRoman, 40])]
    public function testUpstreamFiveZerosFillTheBlockWidth(Font $font, int $width): void
    {
        $html = $this->upstream('ch-unit-001');
        self::assertSame(1, preg_match('/height: \d+ch;\s+width: \d+ch;/', $html, $size));
        self::assertSame(1, preg_match('~<span>(0+)</span>~', $html, $zeros));
        $input = '<style>div {'.$size[0].' background:green; text-align:right}</style><div>'.$zeros[1].'</div>';
        $flow = Flow::read($input, new Paper(200, 120, 0), $font);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertEquals(new Rectangle('008000', 0, 0, $width, 2 * $width), $pages[0][0]);
        self::assertSame(['00000'], array_column($pages[0], 'text'));
        self::assertEquals(0, $pages[0][1]->leftPx);
    }

    public function testUpstreamRootRelativeWidthChangesWithTheDocumentFont(): void
    {
        $html = $this->upstream('rch-invalidation');
        self::assertSame(1, preg_match('/html\s*{[^}]*?(font-size: \d+px;)/', $html, $size));
        self::assertSame(1, preg_match('/width: \d+rch;/', $html, $width));
        $input = '<style>html {'.$size[1].'} div {'.$width[0].' background:green}</style><div>0</div>';
        foreach ([[Font::Courier, 240], [Font::TimesRoman, 200], [Font::Courier, 240]] as [$font, $expected]) {
            $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(), $font)));
            self::assertEquals(new Rectangle('008000', 48, 48, $expected, 50), $pages[0][0]);
        }
    }

    #[TestWith([Font::Courier, 48])]
    #[TestWith([Font::TimesRoman, 40])]
    public function testDigitColumnsAndPageDimensionsUseThePdfFont(Font $font, int $fiveDigits): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/character-width-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, font: $font);
        self::assertEquals([new Paper(6 * $fiveDigits, 96, 0, 18, $fiveDigits, 18, $fiveDigits)], $pdf->papers);
        self::assertStringContainsString('/BaseFont /'.$font->value.' ', $pdf->output());
        preg_match_all('/<([0-9a-f]*)> Tj/', $pdf->output(), $lines);
        self::assertSame(['0000123456', '9876543210', '00015'], array_map('hex2bin', $lines[1]));

        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), $font)));
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('eeeeff', $fiveDigits, 18, 2 * $fiveDigits, 40), $pages[0][0]);
        self::assertEquals(new Rectangle('ffffcc', 4 * $fiveDigits, 58, $fiveDigits, 20), $pages[0][3]);
        self::assertSame([[
            ['0000123456', $fiveDigits, 32],
            ['9876543210', $fiveDigits, 52],
            ['00015', 4 * $fiveDigits, 72],
        ]], $this->lines($pages));
    }

    public function testTimesRomanCanUseSingleDigitWidthsThatWouldBeFractionalInCourier(): void
    {
        $html = '<style>@page {size:12rch 100px; margin:1ch} p {width:1ch; border:1rch solid navy}</style><p>00</p>';
        $pdf = Pdf::html($html, font: Font::TimesRoman);
        self::assertEquals([new Paper(96, 100, 8)], $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '<30> Tj'));

        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, font: Font::Courier);
    }

    #[TestWith([Font::Courier, 96, 120])]
    #[TestWith([Font::TimesRoman, 80, 100])]
    public function testMediaUsesTheInitialSizeWhileMatchedRulesUseTheFinalSize(Font $font, int $initial, int $final): void
    {
        $input = '<style media="(width: 10ch)">@media (height: 15RCH) {'
            .'@page {width:10ch; height:10rch; margin:1ch} p {background:navy; width:5rch; padding-left:1ch}'
            .'}</style><style>html {font-size:20px; line-height:2ch}</style><p>00000</p>';
        $paper = new Paper($initial, $initial + intdiv($initial, 2), 0);
        $unit = intdiv($final, 10);
        $sheet = new Paper(12 * $unit, 12 * $unit, $unit);
        $doc = Pdf::html($input, $paper, $font);
        self::assertEquals([$sheet], $doc->papers);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($input, $paper, $font)));
        self::assertEquals(new Rectangle('000080', $unit, $unit, 6 * $unit, 2 * $unit), $pages[0][0]);
        self::assertSame(2 * $unit, $pages[0][1]->leftPx);
    }

    #[TestWith([Font::Courier, 24])]
    #[TestWith([Font::TimesRoman, 20])]
    public function testInlineAndStylesheetFontSizesUseInitialMetrics(Font $font, int $size): void
    {
        foreach (['<html style="font-size:2.5ch">', '<style>:root {font-size:2.5Rch}</style>'] as $start) {
            $flow = Flow::read($start.'<p>Text</p>', new Paper(), $font);
            self::assertSame($size, $flow->fontSizePx);
        }
    }

    public function testFractionalAdvancesAreScaledBeforeCheckingForWholePixels(): void
    {
        $length = Length::parse('1.25rch');
        self::assertNotNull($length);
        self::assertSame(12, $length->resolve());
        self::assertSame(10, $length->resolve(font: Font::TimesRoman));
        self::assertSame(15, $length->resolve(20));
        self::assertSame(19200, Length::parse('2000ch')?->resolve());
        self::assertSame(19200, Length::parse('2ch')?->resolve(19200, font: Font::TimesRoman));

        $this->expectException(InvalidArgumentException::class);
        $length->resolve(20, font: Font::TimesRoman);
    }

    #[TestWith(['1ch', 16])]
    #[TestWith(['5.00000000000000000001rch', 16])]
    #[TestWith(['2001.25ch', 16])]
    #[TestWith(['9999999999999999999999rch', 16])]
    #[TestWith(['1ch', PHP_INT_MAX])]
    public function testInvalidCharacterWidthsFail(string $input, int $size): void
    {
        $length = Length::parse($input);
        self::assertNotNull($length);
        $this->expectException(InvalidArgumentException::class);
        $length->resolve($size);
    }

    private function upstream(string $name): string
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/'.$name.'.html');
        self::assertIsString($html);

        return $html;
    }
}
