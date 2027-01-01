<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TabSizeTest extends PaginationTestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-text/';

    public function testUpstreamTabSizeValues(): void
    {
        $expected = ['0' => 0, '2.5' => 30, '0px' => 0, '10px' => 10, 'calc(2em + 3ex)' => 67];
        foreach (['valid' => 5, 'invalid' => 4] as $kind => $count) {
            $html = file_get_contents(self::WPT.'parsing/tab-size-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/test_'.$kind.'_value\("tab-size", "([^"]+)"/', $html, $matches);
            self::assertCount($count, $matches[1]);
            $accepted = [];
            foreach ($matches[1] as $value) {
                $css = 'tab-size:'.$value;
                if ($kind === 'valid') {
                    $font = str_starts_with($value, 'calc(') ? 'font:20px Times' : 'font-size:20px';
                    [[$line]] = $this->pages('<pre>&#9;<mark>A</mark></pre>', 'pre {'.$font.';'.$css.'}', '@page {margin:0}');
                    self::assertEquals($expected[$value], $line->decorations()['background'][0]->leftPx, $value);
                    $accepted[] = $value;
                    continue;
                }
                try {
                    Pdf::html('<style media="screen">pre {'.$css.'}</style><pre>A</pre>');
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($css, $error->getMessage());
                }
            }
            self::assertEqualsCanonicalizing($kind === 'valid' ? array_keys($expected) : [], $accepted);
        }
    }

    #[TestWith(['integer', 48])]
    #[TestWith(['length', 20])]
    public function testUpstreamTabWidths(string $name, int $expected): void
    {
        $html = file_get_contents(self::WPT.'tab-size/tab-size-'.$name.'-001.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/tab-size:\s*[\w.]+;/', $html, $rule));
        self::assertSame(1, preg_match('~<pre class="red[^"]*">(.*?)</pre>~', $html, $pre));
        [[$line]] = $this->pages('<pre><mark>'.$pre[1].'</mark></pre>', 'pre {font-size:20px;'.$rule[0].'}', '@page {margin:0}');
        self::assertEquals($expected, $line->decorations()['background'][0]->widthPx);
    }

    public function testUpstreamInlineStopsAlignThreeLetters(): void
    {
        $html = file_get_contents(self::WPT.'tab-size/tab-size-inline-001.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('~<style>(.*?)</style>~s', $html, $style));
        self::assertSame(1, preg_match('~<div>\n(.*?)</div>~s', $html, $div));
        $content = str_replace(["\u{a0}", 'A'], [' ', '<mark>A</mark>'], $div[1]);
        [$lines] = $this->pages('<div>'.$content.'</div>', 'html {font-size:20px}'.$style[1], '@page {margin:0}');
        self::assertCount(3, $lines);
        foreach ($lines as $line) {
            self::assertEquals(120, $line->decorations()['background'][0]->leftPx);
        }
    }

    public function testEachSpanCanChangeTheIntervalOnTheSameSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/tab-size-print.html');
        self::assertIsString($html);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertEquals([[0 => 36, 2 => 24], [0 => 60, 2 => 48], [0 => 36, 2 => 24],
            [0 => 18, 2 => 6], [0 => -12, 2 => -12]], array_column($lines, 'tabAdjustments'));
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame(10, substr_count($pdf->output(), '] TJ'));
    }

    #[TestWith(['4', 24])]
    #[TestWith(['2em', 40])]
    #[TestWith(['2.5', 15])]
    #[TestWith(['+3.5', 21])]
    #[TestWith(['calc(5 / 2)', 15])]
    #[TestWith(['calc(1 +/**/ .5)', 9])]
    #[TestWith(['calc(2 - /**/.5)', 9])]
    #[TestWith(['calc(12px +/**/ .5px * 2)', 13])]
    #[TestWith(['CALC(12PX - /**/.5PX * 2)', 11])]
    #[TestWith(['calc(2ch + 6px)', 30])]
    #[TestWith(['calc(1.25 * 2em)', 50])]
    #[TestWith(['.5in', 48])]
    #[TestWith(['-0', 0])]
    #[TestWith(['-0.0em', 0])]
    #[TestWith(['10vw', 30])]
    public function testOnlyNumbersUseTheChildBlockFont(string $value, int $expected): void
    {
        $css = 'html {font-size:20px;tab-size:'.$value.'} pre {font-size:10px}';
        [[$line]] = $this->pages('<pre>&#9;<mark>X</mark></pre>', $css, '@page {size:300px 50px;margin:0}');
        self::assertEquals($expected, $line->decorations()['background'][0]->leftPx);
    }

    #[TestWith(['inherit', 36])]
    #[TestWith(['unset', 36])]
    #[TestWith(['initial', 96])]
    #[TestWith(['2em', 20])]
    #[TestWith(['4', 48])]
    #[TestWith(['calc(2 + 2)', 48])]
    #[TestWith(['calc(1ch + 4px)', 10])]
    public function testNumbersOnAnInlineUseTheNearestBlockFont(string $value, int $expected): void
    {
        $css = 'pre {font:20px monospace;tab-size:3} span {font-size:10px;tab-size:'.$value.'!important}';
        [[$line]] = $this->pages('<pre><span style="tab-size:1">&#9;</span><mark>X</mark></pre>', $css, '@page {margin:0}');
        self::assertEquals($expected, $line->decorations()['background'][0]->leftPx);
    }

    public function testChangingTheIntervalMidLineKeepsTheOriginAtTheContentEdge(): void
    {
        $html = '<pre>A&#9;<mark>B</mark><span style="tab-size:3">&#9;</span><mark>C</mark>&#9;<mark>D</mark></pre>';
        $css = 'pre {font:20px monospace;padding-left:15px;tab-size:4}';
        [[$line]] = $this->pages($html, $css, '@page {margin:0}');
        self::assertEquals([63, 87, 111], array_column($line->decorations()['background'], 'leftPx'));
    }

    public function testUnitlessFractionsKeepThousandthsOfAPixel(): void
    {
        $css = 'pre {font:15px Helvetica;tab-size:2.5}';
        [[$line]] = $this->pages('<pre>&#9;<mark>A</mark></pre>', $css, '@page {margin:0}');
        self::assertEqualsWithDelta(10.425, $line->decorations()['background'][0]->leftPx, 0.000001);
    }

    public function testCalculatedTabStopsMatchFixedPositions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-tabs-print.html');
        self::assertIsString($html);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertEquals([[0 => 18, 2 => 6], [0 => 9, 2 => 3], [0 => 18, 2 => 6], [0 => 24, 2 => 18]],
            array_column($lines, 'tabAdjustments'));
        $explicit = str_replace(['calc(5 / 2)', 'calc(2ch + 6px)'], ['2.5', '30px'], $html);
        self::assertSame(Pdf::html($explicit)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(2 - 3)'])]
    #[TestWith(['calc(-4)'])]
    #[TestWith(['calc(1ch - 20px)'])]
    #[TestWith(['calc(-2 * 1em)'])]
    public function testNegativeCalculationsGiveZeroAdvance(string $value): void
    {
        $input = '<pre style="tab-size:'.$value.';font-size:20px">A&#9;B</pre>';
        self::assertSame(Pdf::html(str_replace($value, '0', $input))->output(), Pdf::html($input)->output());
    }

    #[TestWith(['1 +/**/.5'])]
    #[TestWith(['1 -/**/.5'])]
    #[TestWith(['1px +/**/.5px * 2'])]
    #[TestWith(['1px -/**/.5px * 2'])]
    public function testCommentsCannotReplaceWhitespaceBeforeADecimal(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<pre style="tab-size:calc('.$expression.')">&#9;X</pre>');
    }

    #[TestWith(['1px + 2'])]
    #[TestWith(['1 + 2px'])]
    #[TestWith(['0 + 1px'])]
    #[TestWith(['0% * 2'])]
    #[TestWith(['2 * 3%'])]
    #[TestWith(['1 / 2em'])]
    #[TestWith(['3/0'])]
    #[TestWith(['1 +/**/ 2/**/- 3'])]
    #[TestWith(['1px +/**/2px'])]
    #[TestWith(['1ch * 2em'])]
    #[TestWith(['2 3'])]
    #[TestWith(['1 + '])]
    public function testNumbersAndLengthsCannotMix(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">pre {tab-size:calc('.$expression.')}</style>X');
    }

    #[TestWith(['5/2'])]
    #[TestWith(['1/3 + 2/3 + 1.5'])]
    #[TestWith(['-0.1 + 2.6'])]
    #[TestWith(['1 - -3/2'])]
    #[TestWith(['9/2 - 4*0.5'])]
    public function testCalculatedNumbersKeepThousandthsOfAPixel(string $value): void
    {
        $css = 'pre {font:15px Helvetica;tab-size:calc('.$value.')}';
        [[$line]] = $this->pages('<pre>&#9;<mark>A</mark></pre>', $css, '@page {margin:0}');
        self::assertEqualsWithDelta(10.425, $line->decorations()['background'][0]->leftPx, 0.000001);
    }

    public function testCalculatedTabIntervalsIncludeBlockSpacing(): void
    {
        $css = 'pre {font:20px Courier;letter-spacing:2px;word-spacing:6px} span {font-size:10px;tab-size:calc(1/2 + 2)}';
        [[$line]] = $this->pages('<pre><span>&#9;</span><mark>X</mark></pre>', $css, '@page {margin:0}');
        self::assertEquals(50, $line->decorations()['background'][0]->leftPx);
    }

    #[TestWith(['1/7', 'tab interval'])]
    #[TestWith(['1.5px + .5px', 'whole number of pixels'])]
    #[TestWith(['19200px + 1px', 'calculated length'])]
    #[TestWith(['20000 * 2', 'tab interval'])]
    #[TestWith([PHP_INT_MAX.' + 1', 'Unsupported CSS declaration: tab-size'])]
    #[TestWith(['-'.PHP_INT_MAX.' - 1', 'Unsupported CSS declaration: tab-size'])]
    #[TestWith(['1/'.PHP_INT_MAX.' + 1/2', 'Unsupported CSS declaration: tab-size'])]
    public function testTheTabCalculationMustFitTheSupportedRange(string $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<pre style="font-size:20px;tab-size:calc('.$value.')">&#9;X</pre>');
    }

    public function testTheViewportLengthUsesTheFirstSheet(): void
    {
        $css = 'pre {font-size:20px;tab-size:calc(10vw + 1ch)} pre + pre {break-before:page}';
        $page = '@page {size:200px 50px;margin:0} @page :first {size:120px 50px}';
        $pages = $this->pages(str_repeat('<pre>&#9;<mark>A</mark></pre>', 2), $css, $page);
        self::assertCount(2, $pages);
        foreach ($pages as [$line]) {
            self::assertEquals(24, $line->decorations()['background'][0]->leftPx);
        }
    }

    #[TestWith(['&#9;<mark>A</mark>B', '<mark>A</mark>B'])]
    #[TestWith(['A&#9;&#9;<mark>B</mark>', 'A<mark>B</mark>'])]
    #[TestWith(['A<mark>B</mark>&#9;', 'A<mark>B</mark>'])]
    #[TestWith(['&#9;<mark>A</mark>&#9;', '<mark>A</mark>'])]
    public function testZeroSizeTabsDoNotAddJustificationGaps(string $tabs, string $plain): void
    {
        foreach ([-3, 0, 3] as $letter) {
            $css = 'pre {font-size:20px;width:120px;tab-size:0;text-align:justify-all;text-justify:inter-character;'
                .'letter-spacing:'.$letter.'px}';
            [[$actual, $expected]] = $this->pages('<pre>'.$tabs.'</pre><pre>'.$plain.'</pre>', $css, '@page {margin:0}');
            self::assertEquals($expected->decorations()['background'][0]->leftPx, $actual->decorations()['background'][0]->leftPx);
            self::assertEquals($expected->decorations()['background'][0]->widthPx, $actual->decorations()['background'][0]->widthPx);
            self::assertEquals($expected->textRightPx(), $actual->textRightPx());
        }
    }

    public function testZeroSizeTabsDoNotChangeJustificationAroundAFixedStop(): void
    {
        $css = 'pre {font-size:20px;width:120px;tab-size:0;text-align:justify-all;text-justify:inter-character}'
            .'span {tab-size:24px}';
        $body = '<pre>&#9;A<span>&#9;</span>&#9;<mark>B</mark>&#9;</pre><pre>A<span>&#9;</span><mark>B</mark></pre>';
        [[$actual, $expected]] = $this->pages($body, $css, '@page {margin:0}');
        self::assertEquals(108, $expected->decorations()['background'][0]->leftPx);
        self::assertEquals(108, $actual->decorations()['background'][0]->leftPx);
        self::assertEquals($expected->textRightPx(), $actual->textRightPx());
    }

    public function testPdfCancelsJustificationOnTheSpaceUsedToCopyAZeroSizeTab(): void
    {
        $html = '<pre style="font-size:20px;width:120px;tab-size:0;text-align:justify-all;text-justify:inter-character">'
            .'&#9;<mark>A</mark>B</pre>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("72.000000 Tc <20> Tj\n[5400.000000] TJ\n<41> Tj\n0 Tc\n<42> Tj", $pdf);
    }

    #[TestWith([0, -3])]
    #[TestWith([0, 3])]
    #[TestWith([48, -3])]
    #[TestWith([48, 3])]
    public function testTrailingTabsReachTheStopWithEitherSignOfLetterSpacing(int $interval, int $letter): void
    {
        $css = 'pre {font-size:20px;width:60px;text-align:right;letter-spacing:'.$letter.'px;tab-size:'.$interval.'px}';
        [[$line]] = $this->pages('<pre><mark>&#9;</mark></pre>', $css, '@page {margin:0}');
        self::assertEquals(60 - $interval, $line->leftPx);
        self::assertEquals(60, $line->textRightPx());
        $marks = $line->decorations()['background'] ?? [];
        self::assertEquals($interval === 0 ? [] : [$interval], array_column($marks, 'widthPx'));
    }

    #[TestWith([-3])]
    #[TestWith([3])]
    public function testTabsAtInlineAndSoftBreakBoundariesKeepTheirFullWidth(int $letter): void
    {
        $css = 'pre {font-size:20px;letter-spacing:'.$letter.'px;tab-size:48px;white-space:break-spaces}';
        $body = '<pre style="width:48px"><mark>&#9;</mark>X</pre><pre><mark>&#9;</mark>X</pre>';
        [[$wrapped, $next, $inline]] = $this->pages($body, $css, '@page {margin:0}');
        self::assertSame('X', $next->text);
        self::assertEquals(48, $wrapped->textRightPx());
        foreach ([$wrapped, $inline] as $line) {
            self::assertEquals(48, $line->decorations()['background'][0]->widthPx);
        }
    }

    public function testCollapsedTabsIgnoreTabSize(): void
    {
        $expected = Pdf::html('<p>A B</p>')->output();
        foreach (['normal', 'pre-line', 'nowrap'] as $mode) {
            self::assertSame($expected, Pdf::html('<p style="tab-size:0;white-space:'.$mode.'">A&#9;&#9;B</p>')->output());
        }
    }

    #[TestWith(['3'])]
    #[TestWith(['calc(6 / 2)'])]
    public function testTabSettingsSurviveRewrappingOnADifferentSheet(string $value): void
    {
        $html = '<pre>ABC <span style="tab-size:'.$value.'">&#9;DE&#9;F</span></pre>';
        $pages = $this->pages($html, 'pre {font-size:20px;white-space:break-spaces}',
            '@page {size:96px 75px;margin:0} @page:first {size:48px 25px}');
        self::assertSame([[['ABC ', 0, 18]], [[' DE F', 0, 18]]], $this->lines($pages));
        self::assertEquals([0 => 24, 3 => 0], $pages[1][0]->tabAdjustments);
        self::assertSame([], $pages[0][0]->tabAdjustments);
    }

    #[TestWith(['0.00001'])]
    #[TestWith(['100000000000000000000'])]
    public function testUnrepresentableIntervalsFailWithoutRounding(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tab interval');
        Pdf::html('<pre style="tab-size:'.$value.'">&#9;X</pre>');
    }

    #[TestWith(['@page {tab-size:initial}'])]
    #[TestWith(['@page {@top-center {tab-size:4}}'])]
    #[TestWith(['pre {tab-size:calc(1 +/**/.5)}'])]
    #[TestWith(['pre {tab-size:calc(1px +/**/.5px * 2)}'])]
    #[TestWith(['pre {tab-size:-.5}'])]
    #[TestWith(['pre {tab-size:+ 5}'])]
    #[TestWith(['pre {tab-size:4 5}'])]
    #[TestWith(['pre {tab-size:4px!important 5px}'])]
    public function testInvalidDeclarationsFailInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$rule.'</style><pre>A</pre>');
    }
}
