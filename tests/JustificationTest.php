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

final class JustificationTest extends TestCase
{
    #[TestWith(['text-align', 8])]
    #[TestWith(['text-align-all', 7])]
    #[TestWith(['text-align-last', 8])]
    public function testUpstreamAlignmentValuesPositionBothLines(string $property, int $count): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-text/parsing/'.$property;
        $html = file_get_contents($path.'-valid.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_value\("'.$property.'", "([^"]+)"/', $html, $matches);
        self::assertCount($count, $matches[1]);
        $styles = '<style>html {font-size:20px; text-align:right; text-align-last:center}</style>';
        foreach ($matches[1] as $value) {
            $css = $property.':'.$value;
            $input = $styles.'<p style="'.$css.'">A B C Order 17</p>';
            [$lines] = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(120, 50, 0))));
            self::assertSame(['A B C', 'Order 17'], array_column($lines, 'text'), $css);

            $first = $property === 'text-align-last' || $value === 'match-parent' ? 'right' : $value;
            $last = match (true) {
                $value === 'match-parent', $property === 'text-align-all' => 'center',
                $value === 'auto' => 'right',
                $property === 'text-align' && $value === 'justify' => 'left',
                default => $value,
            };
            $positions = [
                'left' => [0, 0], 'start' => [0, 0], 'center' => [30, 12], 'end' => [60, 24], 'right' => [60, 24],
                'justify' => [0, 0], 'justify-all' => [0, 0],
            ];
            self::assertEquals([$positions[$first][0], $positions[$last][1]], array_column($lines, 'leftPx'), $css);
            self::assertEquals([
                str_starts_with($first, 'justify') ? 30 : 0,
                str_starts_with($last, 'justify') ? 24 : 0,
            ], array_column($lines, 'wordSpacingPx'), $css);
        }

        $html = file_get_contents($path.'-invalid.html');
        self::assertIsString($html);
        preg_match_all('/test_invalid_value\("'.$property.'", "([^"]+)"/', $html, $matches);
        self::assertCount(5, $matches[1]);
        foreach ($matches[1] as $value) {
            $css = $property.':'.$value;
            try {
                Pdf::html('<style media="screen">p {'.$css.'}</style><p>A B</p>');
                self::fail($css);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
    }

    public function testJustificationStopsBeforeTheSpaceKeptForExtraction(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/justify-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame(['A B C', 'Order 17', 'Paid'], array_column($pages[0], 'text'));
        self::assertEquals([12, 36, 84], array_column($pages[0], 'leftPx'));
        self::assertEquals([30, 0, 0], array_column($pages[0], 'wordSpacingPx'));
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertStringContainsString("22.500000 Tw <4120422043> Tj\n0 Tw\n<20> Tj\n", $bytes);
        self::assertSame(2, substr_count($bytes, ' Tw'));
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $text);
        self::assertSame('A B C Order 17 Paid', hex2bin(implode('', $text[1])));
    }

    public function testJustificationUsesTheNewWidthWhenAParagraphContinuesOnAnotherSheet(): void
    {
        $html = '<style>@page {size:240px 75px; margin:0 12px} @page :first {size:144px 25px}'
            .'html {font-size:20px} div {text-align:JUSTIFY; text-align-last:center}</style>'
            .'<div><p>A B C Order 17 paid in full<br>Thank you</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['A B C'], array_column($pages[0], 'text'));
        self::assertSame(['Order 17 paid in', 'full', 'Thank you'], array_column($pages[1], 'text'));
        $lines = array_merge(...$pages);
        self::assertEquals([12, 12, 96, 66], array_column($lines, 'leftPx'));
        self::assertEquals([30, 8, 0, 0], array_column($lines, 'wordSpacingPx'));
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    public function testJustifiedTimesRomanUsesTheVisibleGlyphWidths(): void
    {
        $html = '<html style="font-size:20px"><body style="text-align:justify-all; color:navy">'
            .'W<span>i</span>   ii<br>W<br><br>Wi ii</body></html>';
        $paper = new Paper(50, 100, 0);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, $paper, Font::TimesRoman)));
        self::assertSame(['Wi ii', 'W', '', 'Wi ii'], array_column($lines, 'text'));
        self::assertEqualsWithDelta([0, 15.56, 25, 0], array_column($lines, 'leftPx'), 0.000001);
        self::assertEqualsWithDelta([9.44, 0, 0, 9.44], array_column($lines, 'wordSpacingPx'), 0.000001);
        $pdf = Pdf::html($html, $paper, Font::TimesRoman)->output();
        self::assertSame(2, substr_count($pdf, "7.080000 Tw <5769206969> Tj\n0 Tw\n"));
    }

    public function testShorthandAndLonghandsCascadeBeforeInheritance(): void
    {
        $html = '<style>html {font-size:20px; text-align:justify-all} p {text-align-last:end !important}'
            .'#total {text-align:center} .note {text-align:right; text-align:match-parent}</style>'
            .'<div><p id="total" style="text-align:justify">A B C Order 17</p>'
            .'<section class="note">A B</section><section style="text-align-last:auto">A B</section></div>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(120, 100, 0))));
        self::assertEquals([0, 24, 0, 0], array_column($lines, 'leftPx'));
        self::assertEquals([30, 0, 84, 0], array_column($lines, 'wordSpacingPx'));
    }

    public function testLastLineAutoUsesTheChildAlignmentAndRootMatchParentMeansStart(): void
    {
        $html = '<style>html {font-size:20px; text-align:center} p {text-align-all:right}</style><p>A B</p>';
        $paper = new Paper(120, 25, 0);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, $paper)));
        self::assertEquals([84], array_column($lines, 'leftPx'));
        $root = str_replace('text-align:center', 'text-align:match-parent; text-align-all:center', $html);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($root, $paper)));
        self::assertEquals([0], array_column($lines, 'leftPx'));
    }

    public function testAFullLineOrAWordSplitAcrossLinesKeepsNormalSpacing(): void
    {
        $text = 'A B<br>ABCDEFG';
        $paper = new Paper(36, 100, 0);
        $html = '<style>html {font-size:20px}</style>';
        $justified = $html.'<body style="text-align:justify-all">'.$text;
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($justified, $paper)));
        self::assertSame(['A B', 'ABC', 'DEF', 'G'], array_column($lines, 'text'));
        self::assertEquals([0, 0, 0, 12], array_column($lines, 'leftPx'));
        $centered = $html.'<body style="text-align:center">'.$text;
        self::assertSame(Pdf::html($centered, $paper)->output(), Pdf::html($justified, $paper)->output());
    }
}
