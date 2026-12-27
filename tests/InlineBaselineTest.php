<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineBaselineTest extends PaginationTestCase
{
    #[TestWith(['valid', 30, 30, false])]
    #[TestWith(['valid', 30, 30, true])]
    #[TestWith(['computed', 23, 23, false])]
    #[TestWith(['computed', 23, 23, true])]
    #[TestWith(['invalid', 9, 0, false])]
    #[TestWith(['invalid', 9, 0, true])]
    public function testUpstreamVerticalAlignValues(string $kind, int $count, int $supported, bool $variable): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-inline/parsing/vertical-align-'.$kind.'.html');
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("vertical-align", "([^"]+)"/', $html, $cases);
        self::assertCount($count, $cases[1]);
        $accepted = 0;
        foreach ($cases[1] as $value) {
            $rule = $variable ? '--position:'.$value.';vertical-align:var(--position)' : 'vertical-align:'.$value;
            $css = 'body {font:30px Courier} span {font:40px/50px Courier;'.$rule.'}';
            $expected = $kind === 'invalid' ? null : match ($value) {
                'baseline', '0', '0px', 'baseline 0', '0px baseline', 'first', 'last',
                'first baseline', 'alphabetic', 'calc(20% - 10px)' => 0,
                '-10px', 'calc(10px - 0.5em)' => -10,
                'sub', 'last baseline sub' => -6,
                'super', 'baseline super', '20%' => 10,
                '0.5em', 'calc(20% + 10px)' => 20,
                '1em last' => 40,
                'middle', 'middle 0' => -2,
                'super middle first' => 8,
                'text-top' => -8,
                'text-bottom', 'ideographic' => 3,
                'central', 'mathematical', 'text-top first 10%' => -3,
                'top' => -9,
                'center' => -3,
                'bottom' => 3,
                default => self::fail($value),
            };
            if ($expected === null) {
                try {
                    $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
                    self::fail('Unexpected `vertical-align` support. '.$value);
                } catch (InvalidArgumentException $error) {
                    self::assertNotEmpty($error->getMessage());
                }
                continue;
            }
            [[$line]] = $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
            self::assertSame($expected === 0 ? [] : [1 => $expected, 2 => 0], $line->riseChanges, $value);
            ++$accepted;
        }
        self::assertSame($supported, $accepted);
    }

    public function testVariablesMoveInlineTextAndPageLabelsOnFacingPages(): void
    {
        $base = __DIR__.'/../proof/fixtures/baseline-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $flow = Flow::read($html, new Paper());
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['x2', 0, 65]], [['x2', 0, 61]]], $this->lines($pages));
        self::assertSame([1 => 13], $pages[0][0]->riseChanges);
        self::assertSame([1 => -4], $pages[1][0]->riseChanges);
        foreach ([['top', 1], ['bottom', -1]] as $index => [$edge, $level]) {
            $box = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame($edge, $box['vertical-align']);
            self::assertSame($level, $box['z-index']);
        }
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testCalculatedShiftsMoveTheNextLineToANewSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-baselines-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['A12B34C', 0, 28]], [['Next', 0, 22]]], $this->lines($pages));
        $first = $pages[0][0];
        self::assertSame([1 => 6, 3 => 0, 4 => -8, 6 => 0], $first->riseChanges);
        self::assertEquals([new Rectangle('000080', 12, 24, 24, 1)], $first->decorations()['underline']);
        self::assertEquals([new Rectangle('ffff00', 48, 21, 24, 20)], $first->decorations()['background']);
        $taller = Flow::read(str_replace('77px', '78px', $html), new Paper());
        self::assertSame([[['A12B34C', 0, 28], ['Next', 0, 68]]], $this->lines(iterator_to_array(TextLayout::pages($taller))));
    }

    public function testOneRuleUsesEachInlineElementsLineHeight(): void
    {
        $css = 'span {vertical-align:calc(25% - 2px)}';
        [[$line]] = $this->pages('<span style="line-height:32px">A</span><span style="line-height:16px">B</span>C',
            $css, '@page {margin:0}');
        self::assertSame([0 => 6, 1 => 2, 2 => 0], $line->riseChanges);
    }

    public function testCalculatedVerticalAlignKeepsTheFirstSheetsViewport(): void
    {
        $css = '@page {size:200px 100px; margin:0} @page :first {size:100px 100px}'
            .'p + p {break-before:page} span {vertical-align:calc(10vw - 2px)}';
        $pages = $this->pages('<p>A<span>B</span></p><p>C<span>D</span></p>', $css, '');
        foreach ($pages as [$line]) {
            self::assertSame([1 => 8], $line->riseChanges);
        }
        self::assertCount(2, $pages);
    }

    #[TestWith(['first first'])]
    #[TestWith(['last 1em first'])]
    #[TestWith(['alphabetic baseline'])]
    #[TestWith(['inherit baseline'])]
    #[TestWith(['first initial'])]
    #[TestWith(['last sub unset'])]
    #[TestWith(['first 0 1px'])]
    #[TestWith(['super calc(5px)'])]
    #[TestWith(['calc(10px + 1)'])]
    #[TestWith(['calc(10px / 0)'])]
    #[TestWith(['calc(10px +/**/.5em)'])]
    #[TestWith(['calc(1% - 2px)'])]
    #[TestWith(['calc(19200px + 1px)'])]
    #[TestWith(['calc(-19200px - 1px)'])]
    public function testInvalidVerticalAlignCombinations(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<span style="vertical-align:'.$value.'">X</span>');
    }

    public function testSubscriptAndSuperscriptExpandOppositeSidesOfTheLine(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inline-baselines-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['2X3', 0, 32], ['Y', 0, 74]]], $this->lines($pages));
        [[$first, $last]] = $pages;
        self::assertSame(25, $first->fontSizePx);
        self::assertSame([1 => 30, 2 => 25], $first->sizeChanges);
        self::assertSame([-6, 0, 10], $first->riseChanges);
        self::assertSame([], $last->riseChanges);
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertSame(2, substr_count($bytes, ' Tm '));
        self::assertStringContainsString("-4.50 Ts <32> Tj\n0.00 Ts /F1 22.50 Tf <58> Tj\n"
            ."7.50 Ts /F1 18.75 Tf <33> Tj\n0.00 Ts <20> Tj", $bytes);
    }

    #[TestWith(['small', 'baseline'])]
    #[TestWith(['sub', 'sub'])]
    #[TestWith(['sup', 'super'])]
    public function testElementDefaultsAndAuthorOverrides(string $name, string $alignment): void
    {
        $body = '<p>A<'.$name.'>B</'.$name.'>C</p>';
        $styled = '<p>A<span style="font-size:smaller;vertical-align:'.$alignment.'">B</span>C</p>';
        self::assertSame(Pdf::html($styled)->output(), Pdf::html($body)->output());
        foreach (['baseline', 'initial', 'unset', 'inherit'] as $reset) {
            $css = '<style>'.$name.' {font-size:inherit; vertical-align:'.$reset.'}</style>';
            self::assertSame(Pdf::html('ABC')->output(), Pdf::html($css.$body)->output());
        }
    }

    public function testNestedScriptsMoveRelativeToTheParentAndRestoreEarlierPositions(): void
    {
        $body = '<p>A<sup>B<sub>C</sub>D</sup>E<small>F</small>G</p>';
        [[$line]] = $this->pages($body, 'p {font:30px monospace}', '@page {margin:0}');
        self::assertSame([1 => 10, 2 => 5, 3 => 10, 4 => 0], $line->riseChanges);
        self::assertSame([1 => 25, 2 => 21, 3 => 25, 4 => 30, 5 => 25, 6 => 30], $line->sizeChanges);
        self::assertSame(32, $line->baselinePx);
    }

    #[TestWith(['calc(25% - 2px)', 6])]
    #[TestWith(['calc(-25% + 2px)', -6])]
    #[TestWith(['first calc(2 * 1ch / 3) alphabetic', 8])]
    #[TestWith(['CaLc(10vw - .5em) LAST', 10])]
    #[TestWith(['calc(1lh / 2 - 1rlh)', -4])]
    #[TestWith(['alphabetic/**/last/**/calc(25% +/**/ .5em)', 18])]
    #[TestWith(['+10px', 10])]
    #[TestWith(['-0.5em', -10])]
    #[TestWith(['25%', 8])]
    #[TestWith(['-25%', -8])]
    #[TestWith(['.5lh', 16])]
    #[TestWith(['1rem', 16])]
    #[TestWith(['10vw', 20])]
    #[TestWith(['sUpEr', 5])]
    #[TestWith(['sub', -3])]
    public function testVerticalAlignIsIndependentOfFontSize(string $value, int $expected): void
    {
        $css = 'span {font:20px/32px monospace; vertical-align:'.$value.'!important}';
        [[$line]] = $this->pages('A<span style="vertical-align:baseline">B</span>C', $css,
            '@page {size:200px 100px; margin:0}');
        self::assertSame([1 => $expected, 2 => 0], $line->riseChanges);
        self::assertSame([1 => 20, 2 => 16], $line->sizeChanges);
    }

    #[TestWith(['super', 10, 18])]
    #[TestWith(['sub', -6, -11])]
    #[TestWith(['25%', 8, 16])]
    #[TestWith(['last baseline calc(25% - 2px)', 6, 12])]
    #[TestWith(['-.2em', -5, -10])]
    public function testExplicitInheritanceAppliesTheComputedValueAgain(string $value, int $outer, int $inner): void
    {
        $css = 'p {font:30px Courier} span {font-size:25px; vertical-align:'.$value.'}'
            .'i {font-size:20px; vertical-align:inherit}';
        [[$line]] = $this->pages('<p><span>A<i>B</i><b>C</b></span>D</p>', $css, '@page {margin:0}');
        self::assertSame([0 => $outer, 1 => $inner, 2 => $outer, 3 => 0], $line->riseChanges);
    }

    public function testDecorationsStayWithTheBaselineOfTheElementThatStartedThem(): void
    {
        $css = 'p {font:20px Courier; text-decoration:underline navy}'
            .'sup {font-size:inherit; vertical-align:5px; text-decoration:underline green}';
        [[$line]] = $this->pages('<p>A<sup>B</sup>C</p>', $css, '@page {margin:0}');
        self::assertEquals([
            new Rectangle('000080', 0, 25, 36, 1),
            new Rectangle('008000', 12, 20, 12, 1),
        ], $line->decorations()['underline']);
    }

    public function testRewrappedScriptsStartEachSheetAtTheRightHeight(): void
    {
        $css = '@page {size:48px 60px; margin:0} @page:first {size:24px 30px}'
            .'span {font:20px monospace; vertical-align:6px} p {font:10px Courier}';
        $body = '<p><span>ABCDEF</span>G</p>';
        $pages = $this->pages($body, $css, '');
        self::assertSame([[['AB', 0, 24]], [['CDEF', 0, 24], ['G', 0, 37]]], $this->lines($pages));
        self::assertSame([0 => 6], $pages[1][0]->riseChanges);
        self::assertSame([], $pages[1][1]->riseChanges);
        self::assertSame(2, substr_count(Pdf::html('<style>'.$css.'</style>'.$body)->output(), "0 Ts\n"));
    }

    public function testShiftedTextKeepsTheOriginalBookmarkAndLanguage(): void
    {
        $html = '<h1 style="text-transform:uppercase">m<sup lang="fr">a</sup></h1><p>b</p>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/Title <6d61>', $pdf);
        self::assertStringContainsString('/XYZ 0 756.00 null', $pdf);
        self::assertStringContainsString("/Span << /Lang (fr) >> BDC\n3.75 Ts /F2 9.75 Tf <41> Tj", $pdf);
        self::assertSame(1, substr_count($pdf, "0 Ts\n"));
    }

    #[TestWith(['<span style="vertical-align:1.5px">X</span>'])]
    #[TestWith(['<span style="vertical-align:1">X</span>'])]
    #[TestWith(['<p style="vertical-align:sub">X</p>'])]
    #[TestWith(['<br style="vertical-align:baseline">'])]
    #[TestWith(['<sub style="vertical-align:-1500px">X</sub>'])]
    #[TestWith(['<sup style="vertical-align:1500px">X</sup>'])]
    #[TestWith(['<style>@page {vertical-align:super}</style>X'])]
    public function testInvalidOffsetsUnsupportedContextsAndOverflowFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
