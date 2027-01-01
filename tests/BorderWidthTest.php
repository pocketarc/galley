<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BorderWidthTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-borders/parsing/border-width-';

    private static function widths(string $css): array
    {
        $widths = array_column(Declarations::parse($css), 1, 0);

        return array_map(static fn (Length $width) => $width->resolve(), $widths);
    }

    #[TestWith(['css-borders', 'border-width'])]
    #[TestWith(['css-logical', 'border-block-width'])]
    #[TestWith(['css-logical', 'border-inline-width'])]
    public function testUpstreamComputedBorderWidths(string $module, string $property): void
    {
        $path = __DIR__.'/../proof/wpt/css/'.$module.'/parsing/'.$property.'-computed.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        self::assertStringContainsString('font-size: 40px', $html);
        preg_match_all('/test_computed_value\("([^"]+)", "([^"]+)"(?:, (.+))?\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount(10, $cases);
        $render = static fn (string $css) => Pdf::html(
            '<style>@page {margin:100px; font-size:40px; border:7px solid; '.$css.';'
            .' @top-center {content:"A"; border:7px solid; '.$css.'}}'
            .' p {font-size:40px; border:7px solid; '.$css.'}</style><p>Line</p>'
        )->output();
        foreach ($cases as $case) {
            [, $name, $value] = $case;
            $expected = strtr($case[3] ?? $value, [
                'thinWidth' => '1px', 'mediumWidth' => '3px', 'thickWidth' => '5px', '"' => '', ' + ' => '',
            ]);
            [$first, $second, $third, $fourth] = array_pad(explode(' ', $expected), 4, null);
            $sides = match ($name) {
                'border-width' => [
                    'top' => $first, 'right' => $second ?? $first,
                    'bottom' => $third ?? $first, 'left' => $fourth ?? $second ?? $first,
                ],
                'border-block-width' => ['top' => $first, 'bottom' => $second ?? $first],
                'border-inline-width' => ['left' => $first, 'right' => $second ?? $first],
                'border-top-width', 'border-block-start-width' => ['top' => $first],
                'border-bottom-width', 'border-block-end-width' => ['bottom' => $first],
                'border-left-width', 'border-inline-start-width' => ['left' => $first],
                'border-right-width', 'border-inline-end-width' => ['right' => $first],
                default => self::fail($name),
            };
            $reference = '';
            foreach ($sides as $side => $width) {
                $reference .= 'border-'.$side.':solid '.$width.';';
            }
            $css = $name.':'.$value;
            self::assertSame($render($reference), $render($css), $css);
        }
    }

    public function testUpstreamValidWidthsResolveToPixels(): void
    {
        $html = file_get_contents(self::WPT.'valid.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_value\("([^"]+)", "([^"]+)"\)/', $html, $cases, PREG_SET_ORDER);
        self::assertCount(6, $cases);
        $edges = ['border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width'];
        $expected = [
            'border-width:1em' => array_fill_keys($edges, 16),
            'border-width:2px thin medium thick' => array_combine($edges, [2, 1, 3, 5]),
            'border-top-width:0px' => ['border-top-width' => 0],
            'border-right-width:thin' => ['border-right-width' => 1],
            'border-bottom-width:medium' => ['border-bottom-width' => 3],
            'border-left-width:thick' => ['border-left-width' => 5],
        ];
        foreach ($cases as [, $name, $value]) {
            $css = $name.':'.$value;
            self::assertSame($expected[$css], self::widths($css), $css);
        }
    }

    public function testUpstreamInvalidWidthsFail(): void
    {
        $html = file_get_contents(self::WPT.'invalid.html');
        self::assertIsString($html);
        preg_match_all('/test_invalid_value\("border-width", "([^"]+)"\)/', $html, $cases);
        self::assertCount(3, $cases[1]);
        foreach ($cases[1] as $value) {
            try {
                Declarations::parse('border-width:'.$value);
                self::fail($value);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($value, $error->getMessage());
            }
        }
    }

    public function testUpstreamShorthandsSetTheExpectedLonghands(): void
    {
        $html = file_get_contents(self::WPT.'shorthand.html');
        self::assertIsString($html);
        preg_match_all("/test_shorthand_value\('border-width', '([^']+)', \{([^}]+)}/", $html, $cases, PREG_SET_ORDER);
        self::assertCount(4, $cases);
        $keywords = ['thin' => 1, 'medium' => 3, 'thick' => 5];
        foreach ($cases as [, $value, $sides]) {
            preg_match_all("/'([^']+)': '([^']+)'/", $sides, $pairs, PREG_SET_ORDER);
            self::assertCount(4, $pairs);
            $expected = [];
            foreach ($pairs as [, $name, $width]) {
                $expected[$name] = $keywords[$width] ?? intval($width);
            }
            self::assertSame($expected, self::widths('border-width:'.$value), $value);
        }
    }

    public function testShorthandsReuseParsedWidthsAcrossEdges(): void
    {
        $widths = array_column(Declarations::parse('border-width:2px'), 1);
        self::assertSame(array_fill(0, 4, $widths[0]), $widths);

        $widths = array_column(Declarations::parse('border-width:thin 2px thick'), 1);
        self::assertSame($widths[1], $widths[3]);

        $widths = array_column(Declarations::parse('border-inline-width:1em'), 1);
        self::assertSame($widths[0], $widths[1]);
    }

    private static function pages(string $html): array
    {
        return iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(120, 80, 0))));
    }

    #[TestWith(['border:solid+.25em red', 4, 4, 4, 4])]
    #[TestWith(['border:calc(1em / 4)solid; border-color:rgb(255/**/0 0)', 4, 4, 4, 4])]
    #[TestWith(['border:solid red; border-width:calc(1px)calc(2px)', 1, 2, 1, 2])]
    #[TestWith(['border:solid red; border-inline-width:calc(1px)2px; border-block-width:calc(4px / 2)thick', 2, 2, 5, 1])]
    #[TestWith(['border:solid red; border-width:calc(1px + 1px)calc(3px)calc(4px).5em', 2, 3, 4, 8])]
    #[TestWith(['border: solid calc(1em / 4 + 1px) rgb(255/**/0 0)', 5, 5, 5, 5])]
    #[TestWith(['border:solid red; border-width:calc(.5em - 4px) calc(5vw + 1px) thin calc(.5lh)', 4, 7, 1, 10])]
    #[TestWith(['border:solid red; border-block-width:calc(1rem - 9px) calc(1lh / 4); '
        .'border-inline-width:calc(10vh / 2) calc(.25em + 2px)', 7, 6, 5, 4])]
    #[TestWith(['border: red solid', 3, 3, 3, 3])]
    #[TestWith(['border: solid red; border-width: THIN', 1, 1, 1, 1])]
    #[TestWith(['border: thick solid red; border-width: medium thick', 3, 5, 3, 5])]
    #[TestWith(['border: solid; border-color: red; border-width: 1px 2px 3px', 1, 2, 3, 2])]
    #[TestWith(['border: solid#f00; border-width: .5em 5vw .5lh 5vh', 8, 6, 10, 4])]
    #[TestWith(['border-style: solid; border-color: rgb(255 0 0); border-top-width: 6pt; '
        .'border-right-width: thin; border-bottom-width: 1rem; border-left-width: thick', 8, 1, 16, 5])]
    public function testEachWidthSetsThePaintedEdgeAndContentPosition(
        string $css, int $top, int $right, int $bottom, int $left,
    ): void {
        $pages = self::pages('<p style="background:yellow; '.$css.'">A</p>B');
        self::assertCount(1, $pages);
        [$page] = $pages;
        self::assertCount(7, $page);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 120, $top), $page);
        self::assertContainsEquals(new Rectangle('ff0000', 120 - $right, $top, $right, 20), $page);
        self::assertContainsEquals(new Rectangle('ff0000', 0, $top + 20, 120, $bottom), $page);
        self::assertContainsEquals(new Rectangle('ff0000', 0, $top, $left, 20), $page);
        self::assertContainsEquals(new Rectangle('ffff00', $left, $top, 120 - $left - $right, 20), $page);
        self::assertSame([$left, 0], [$page[5]->leftPx, $page[6]->leftPx]);
        self::assertSame([14 + $top, 34 + $top + $bottom], array_column($page, 'baselinePx'));
    }

    public function testEachWidthCompetesIndependentlyWithTheShorthand(): void
    {
        $html = '<style>p {border-left-width:7px !important; border-color:green !important}'
            .'#note {border-top-width:5px} p {border:solid red; border-width:1px 2px 3px 4px}'
            .'</style><p id="note" style="border-right-width:0; border-left-width:6px">A</p>';
        [$page] = self::pages($html);
        self::assertCount(4, $page);
        self::assertContainsEquals(new Rectangle('008000', 0, 0, 120, 5), $page);
        self::assertContainsEquals(new Rectangle('008000', 0, 25, 120, 3), $page);
        self::assertContainsEquals(new Rectangle('008000', 0, 5, 7, 20), $page);
        self::assertSame(7, $page[3]->leftPx);
    }

    #[TestWith(['border-style:solid'])]
    #[TestWith(['border:thick red; border:solid'])]
    #[TestWith(['border:solid red; border-color:currentColor'])]
    #[TestWith(['border:solid !important; border-width:0; border-style:none; border-color:red'])]
    public function testSolidDefaultsToMediumAndTheFinalInheritedTextColor(string $css): void
    {
        [$page] = self::pages('<div style="color:navy"><p style="'.$css.'">A</p></div>');
        self::assertCount(5, $page);
        self::assertContainsEquals(new Rectangle('000080', 0, 0, 120, 3), $page);
        self::assertContainsEquals(new Rectangle('000080', 0, 23, 120, 3), $page);
        self::assertContainsEquals(new Rectangle('000080', 0, 3, 3, 20), $page);
        self::assertContainsEquals(new Rectangle('000080', 117, 3, 3, 20), $page);
    }

    #[TestWith(['border:solid -0px'])]
    #[TestWith(['border:solid; border-inline-width:-0em; border-block-width:-0.0px'])]
    #[TestWith(['border:calc(8px - 1em) double red'])]
    #[TestWith(['border:calc(1em - 16px) solid'])]
    #[TestWith(['border:calc(.1em + 1px) hidden'])]
    #[TestWith(['border-width:100px; border-color:blue'])]
    #[TestWith(['border:solid; border:5px red'])]
    #[TestWith(['border:solid; border:none'])]
    #[TestWith(['border:solid; border-width:0'])]
    #[TestWith(['border-style:none !important; border:solid 1vw red'])]
    public function testInactiveEdgesLeaveTheFullContentAreaAvailable(string $css): void
    {
        $html = '<p style="background:yellow; width:100%; height:80px; '.$css.'">A</p>';
        [$page] = self::pages($html);
        self::assertCount(2, $page);
        self::assertEquals(new Rectangle('ffff00', 0, 0, 120, 80), $page[0]);
        self::assertSame(0, $page[1]->leftPx);
        self::assertSame(14, $page[1]->baselinePx);
    }

    public function testSideBordersContinueAcrossAForcedBreakWithoutAnExtraRow(): void
    {
        $html = '<div style="border:solid navy; border-width:0 5px 0 7px">A'
            .'<p style="break-before:page">B</p></div>';
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        foreach (['A', 'B'] as $index => $letter) {
            $page = $pages[$index];
            self::assertCount(3, $page);
            self::assertContainsEquals(new Rectangle('000080', 0, 0, 7, 20), $page);
            self::assertContainsEquals(new Rectangle('000080', 115, 0, 5, 20), $page);
            self::assertSame($letter, $page[2]->text);
            self::assertSame(7, $page[2]->leftPx);
            self::assertSame(14, $page[2]->baselinePx);
        }
    }

    public function testWiderSecondSheetRewrapsBetweenTheSameTwoSideBorders(): void
    {
        $html = '<style>@page {size:108px 27px} @page :first {size:60px 24px}</style>'
            .'<p style="border:solid navy; border-width:4px 5px 7px 7px; background:yellow">123456789012345</p>';
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        [$first, $second] = $pages;
        self::assertCount(5, $first);
        self::assertCount(5, $second);
        self::assertContainsEquals(new Rectangle('000080', 0, 0, 60, 4), $first);
        self::assertContainsEquals(new Rectangle('000080', 0, 4, 7, 20), $first);
        self::assertContainsEquals(new Rectangle('000080', 55, 4, 5, 20), $first);
        self::assertContainsEquals(new Rectangle('ffff00', 7, 4, 48, 20), $first);
        self::assertContainsEquals(new Rectangle('000080', 0, 20, 108, 7), $second);
        self::assertContainsEquals(new Rectangle('000080', 0, 0, 7, 20), $second);
        self::assertContainsEquals(new Rectangle('000080', 103, 0, 5, 20), $second);
        self::assertContainsEquals(new Rectangle('ffff00', 7, 0, 96, 20), $second);
        self::assertSame(['12345'], array_column($first, 'text'));
        self::assertSame(['6789012345'], array_column($second, 'text'));
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testBorderBoxLimitsIncludeTheTwoWidthsOnEachAxis(string $dimension): void
    {
        $html = '<p style="border:solid; border-width:2px 4px 6px 8px; padding:2px 0; margin:0 auto; '
            .'box-sizing:border-box; max-width:50%; '.$dimension.':32px">12345</p>B';
        [$page] = self::pages($html);
        self::assertSame(['12345', 'B'], array_column($page, 'text'));
        self::assertSame([18, 46], array_column($page, 'baselinePx'));
        self::assertContainsEquals(new Rectangle('000000', 30, 0, 60, 2), $page);
        self::assertContainsEquals(new Rectangle('000000', 30, 26, 60, 6), $page);
        self::assertSame(38, $page[4]->leftPx);
    }

    #[TestWith(['border-top:solid calc(12px - 10vw)', 2])]
    #[TestWith(['border-block-end:solid calc(10vh + 2px)', 8])]
    #[TestWith(['border:solid calc(10vw - 12px)', 0])]
    #[TestWith(['border:solid calc(1rem - 1em)', 0])]
    #[TestWith(['border-style:solid', 6])]
    #[TestWith(['border: solid; border-width: 0 0 100vh', 60])]
    #[TestWith(['border: solid; border-width: 5px 0 0', 5])]
    #[TestWith(['border: solid; border-width: 0 5px', 0])]
    #[TestWith(['border-width: 100vh', 0])]
    public function testOnlyTopAndBottomEdgesGiveAnEmptyBlockItsOwnSheet(string $css, int $height): void
    {
        $html = '<style>@page Cover:first {size:100px 60px}</style><div style="page:Cover; '.$css.'"></div>A';
        $paper = new Paper(120, 80, 0);
        $pdf = Pdf::html($html, $paper);
        if ($height === 0) {
            self::assertEquals([$paper], $pdf->papers);
            self::assertStringNotContainsString(' re f', $pdf->output());
            return;
        }
        self::assertEquals([new Paper(100, 60, 0), $paper], $pdf->papers);
        [$cover, $body] = self::pages($html);
        self::assertSame($height, array_sum(array_column($cover, 'heightPx')));
        self::assertSame(['A'], array_column($body, 'text'));
    }

    #[TestWith(['<p style="border:solid; border-width:0 111px 0 0"></p>'])]
    #[TestWith(['A<div style="border:solid; border-width:0 0 0 111px"></div>B'])]
    #[TestWith(['<p style="border:solid; border-width:61px 0 0">A<br>B</p>'])]
    #[TestWith(['<p style="border:solid; border-width:0 0 61px">A<br>B</p>'])]
    #[TestWith(['<div style="border:solid; border-width:60px 0 21px"></div>'])]
    #[TestWith(['<p style="border:solid; border-width:2px 0 7px; box-sizing:border-box; height:28px">A</p>'])]
    public function testEdgesMustFitWithTheContentTheyEnclose(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::pages($html);
    }

    public function testAnEmptyBlockUsesTheInheritedFontToSelectTheFirstSheet(): void
    {
        $html = '<style>@page Cover:first {size:100px 60px} body {font-size:20px}'
            .'section {font-size:150%} p {page:Cover; border-top:solid calc(30px - 1em)}</style>'
            .'<section><p></p></section>A';
        $paper = new Paper(120, 80, 0);
        self::assertEquals([$paper], Pdf::html($html, $paper)->papers);
        $visible = str_replace('30px - 1em', '1em - 24px', $html);
        self::assertEquals([new Paper(100, 60, 0), $paper], Pdf::html($visible, $paper)->papers);
        self::assertContainsEquals(new Rectangle('000000', 0, 0, 100, 6), self::pages($visible)[0]);
    }

    public function testAnEmptyGeneratedBlockUsesItsOwnFontToSelectTheFirstSheet(): void
    {
        $html = '<style>@page Cover:first {size:100px 60px} p::before {content:"";display:block;'
            .'page:Cover;font-size:20px;border-top:solid calc(1em - 16px)}</style><p>A</p>';
        [$cover, $body] = self::pages($html);
        self::assertContainsEquals(new Rectangle('000000', 0, 0, 100, 4), $cover);
        self::assertSame(['A'], array_column($body, 'text'));
    }

    #[TestWith([''])]
    #[TestWith(['border-top:solid calc(5vw - 10px)'])]
    #[TestWith(['border-top:solid calc(5vw - 5vw + 2px)'])]
    #[TestWith(['height:26px;border-block:solid;border-block-width:calc(5vw) calc(10px - 5vw)'])]
    public function testUnchangedBordersDoNotChangeThePageUsedForPercentageHeights(string $border): void
    {
        $html = '<style>@page Label {size:160px 100px} div {height:16px;box-sizing:border-box;padding-block:5vw;'.$border.'}'
            .'em::before {content:"";display:block;page:Label;min-height:100%}</style>'
            .'<section style="border-top:solid calc(5vw - 10px)"></section><div><em></em></div>';
        $paper = new Paper(120, 100, 0);
        self::assertEquals([$paper], Pdf::html($html, $paper)->papers);
    }

    #[TestWith(['border-top:solid calc(10vw - 20px)', '101px 60px'])]
    #[TestWith(['border-block-end:double calc(10vh - 8px)', '100px 61px'])]
    public function testAnUnusedCoverDoesNotRequireWholePixelBorders(string $border, string $size): void
    {
        $html = '<style>@page Cover:first {size:'.$size.'}</style><div style="page:Cover;'.$border.'"></div>A';
        $paper = new Paper(120, 80, 0);
        self::assertEquals([$paper], Pdf::html($html, $paper)->papers);
        [$page] = self::pages($html);
        self::assertCount(1, $page);
        self::assertSame(['A', 0, 14], [$page[0]->text, $page[0]->leftPx, $page[0]->baselinePx]);
    }

    #[TestWith([100, 121, 'A'])]
    #[TestWith([101, 121, 'A'])]
    #[TestWith([101, 120, '<p style="page:Cover">A</p>'])]
    public function testTheFirstSheetRequiresWholePixelBorderTerms(int $cover, int $body, string $next): void
    {
        $html = '<style>@page Cover:first {size:'.$cover.'px 60px}</style>'
            .'<div style="page:Cover;border-top:solid calc(10vw - 20px)"></div>'.$next;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Flow::read($html, new Paper($body, 80, 0));
    }

    public function testEmptyBlockWithSheetDependentBorderCausesViewportSelectionCycle(): void
    {
        $css = '<style>@page Cover:first {size:100px 60px} html {border:solid}</style>';
        $root = $css.'<body style="page:Cover"></body>';
        self::assertEquals([new Paper(100, 60, 0)], Pdf::html($root, new Paper(120, 80, 0))->papers);
        $html = $css.'<div style="page:Cover; border-top:solid calc(10vw - 10px)"></div>A';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Flow::read($html, new Paper(120, 80, 0));
    }

    public function testOnlyAnActiveBorderNeedsAWholePixelWidth(): void
    {
        $rule = 'border:solid calc(.1em + 1px)';
        self::assertEquals(self::pages('<p>A</p>'), self::pages('<p style="'.$rule.';border-style:none">A</p>'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        self::pages('<p style="'.$rule.'">A</p>');
    }

    public function testTheFirstSheetSetsTheViewportForBothFragments(): void
    {
        $html = '<style>@page {size:200px 40px; margin:0} @page :first {size:100px 40px}'
            .'p {border-inline:calc(5vw + 1px) solid navy}</style><p>A<br>B<br>C</p>';
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        foreach ([100, 200] as $index => $width) {
            self::assertContainsEquals(new Rectangle('000080', $width - 6, 0, 6, $index === 0 ? 40 : 20), $pages[$index]);
        }
    }

    #[TestWith(['p {border:calc(1px/**/+ 1px) solid}'])]
    #[TestWith(['p {border-left-width:calc(1px +/**/1px)}'])]
    #[TestWith(['p {border:calc(0% + 1px) double}'])]
    #[TestWith(['p {border:calc(1px) calc(2px) solid}'])]
    #[TestWith(['p {border-width:calc(1px + 0)}'])]
    #[TestWith(['p {border-width:calc(1px / 0)}'])]
    #[TestWith(['p {border-width:thin thin thin calc(2px) thick}'])]
    #[TestWith(['p {border-width:calc(1px)calc(2px)calc(3px)calc(4px)5px}'])]
    #[TestWith(['p {border-inline-width:calc(1px)calc(2px)thin}'])]
    #[TestWith(['p {border-top-width:calc(2px)1px}'])]
    #[TestWith(['p {border-width:calc(1px)calc(2px+ 1px)}'])]
    #[TestWith(['p {border-width:calc(1px -2px)calc(3px)}'])]
    #[TestWith(['p {border-inline-width:calc(1px) thick thin}'])]
    #[TestWith(['@page {border-block:calc(1vi + 2px) solid}'])]
    #[TestWith(['@page {@top-left {border-width:calc(2px + 1vh)}}'])]
    #[TestWith(['p {border-width:1px 2px 3px 4px 5px}'])]
    #[TestWith(['p {border-width:1px -2px}'])]
    #[TestWith(['p {border-width:0%}'])]
    #[TestWith(['p {border-left-width: thin thick}'])]
    #[TestWith(['p {border-bottom-width: 0.5px}'])]
    #[TestWith(['p {border-top-width: auto}'])]
    #[TestWith(['p {border: thin thick solid}'])]
    #[TestWith(['p {border: 2px 1px}'])]
    #[TestWith(['p {border: solid none}'])]
    #[TestWith(['p {border: red blue}'])]
    #[TestWith(['p {border-style: dotted}'])]
    #[TestWith(['p {border-style: solid none solid none solid}'])]
    #[TestWith(['p {border-color: red, blue}'])]
    #[TestWith(['p {border-left-color: blue red}'])]
    #[TestWith(['body {border-width:0%}'])]
    #[TestWith(['head {border-color:navy}'])]
    #[TestWith(['span {border-right-width:0}'])]
    #[TestWith(['@page {border-style:dashed}'])]
    #[TestWith(['@page {@top-left {border-width:1vw}}'])]
    public function testUnsupportedPropertiesAndValuesFailEvenInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$css.'}</style><p><span>A</span></p>');
    }
}
