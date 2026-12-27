<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class CssTest extends TestCase
{
    #[DataProvider('paginationCases')]
    public function testUpstreamPageGeometryAndContents(string $name, array $expected): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/basic-pagination-'.$name.'.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        if (str_ends_with($name, '-print')) {
            $fallbacks = preg_replace('/(break-before|break-after):\s*([a-z]+);/', '$1:var(--missing,$2);', $html, count: $count);
            self::assertGreaterThan(0, $count);
            self::assertIsString($fallbacks);
            self::assertSame($pdf->output(), Pdf::html($fallbacks)->output());
        }
        self::assertEquals(new Paper(293, 293, $name === '003-print-ref' ? 0 : 5), $pdf->paper);
        self::assertStringContainsString('/MediaBox [0 0 219.75 219.75]', $pdf->output());
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(count($expected), $streams[1]);
        foreach ($expected as $index => $text) {
            $stream = $streams[1][$index];
            self::assertStringContainsString("/Artifact BMC\nq\n1.000000 1.000000 0.000000 rg\n", $stream);
            self::assertStringContainsString('3.75 3.75 212.25 212.25 re f', $stream);
            if ($name === '003-print-ref') {
                self::assertStringContainsString("1.000000 1.000000 1.000000 rg\n0.00 216.00 219.75 3.75 re f", $stream);
            }
            preg_match_all('/<([0-9a-f]*)> Tj/', $stream, $lines);
            self::assertSame($text, hex2bin(implode('', $lines[1])));
            if ($text !== '') {
                self::assertStringContainsString('3.75 205.50 Tm', $stream);
            }
        }
    }

    public static function paginationCases(): iterable
    {
        yield ['001-print', ['Page']];
        yield ['001-print-ref', ['Page']];
        yield ['002-print', ['Page one', 'Page two']];
        yield ['002-print-ref', ['Page one', 'Page two']];
        yield ['003-print', ['Page one', 'Page two']];
        yield ['003-print-ref', ['Page one', 'Page two']];
        yield ['004-print', ['Page', '']];
        yield ['004-print-ref', ['Page']];
        yield ['005-print', ['', 'Page']];
    }

    public function testPageDeclarationsOverrideOnlyTheSpecifiedPaperDefaults(): void
    {
        $html = '<style>@page { size: 160px 100px !important } @page { size: 200px }</style>Test';
        $pdf = Pdf::html($html, new Paper(120, 90, 6));
        self::assertEquals(new Paper(160, 100, 6), $pdf->paper);
        self::assertStringContainsString('/MediaBox [0 0 120.00 75.00]', $pdf->output());
        self::assertStringContainsString('4.50 60.00 Tm', $pdf->output());
        self::assertEquals(new Paper(120, 90, 0), Pdf::html('<style>@page{margin:0}</style>Test', new Paper(120, 90, 6))->paper);
    }

    public function testDeclarationsCascadePerPropertyAcrossTheEntireDocument(): void
    {
        $html = '<style>#part { width: 48px; margin-left: 2px } p.note { margin-left: 9px !important }</style>'
            .'<p class="other note" id="part" style="margin-left: 1px; padding-left: 3px !important">123456</p>'
            .'<style>p { width: 120px } .note {margin-left: 5px !important} '
            .'p.note, div { margin-left: 10px !IMPORTANT; padding-left: 8px !important }</style>';
        $pages = $this->layout($html);
        self::assertSame(['12345', '6'], array_column($pages[0], 'text'));
        self::assertSame([13, 13], array_column($pages[0], 'leftPx'));
    }

    public function testBackgroundShorthandAndLonghandShareTheSamePriority(): void
    {
        $html = '<style>body {background: red; background-color: #3366CC !important}</style>'
            .'<body style="background: green">A<p style="break-before:page">B</p></body>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(2, substr_count($pdf, "0.200000 0.400000 0.800000 rg\n"));
        self::assertSame(2, substr_count($pdf, "re f\nQ\nEMC\n/P "));
    }

    public function testInlinePrecedenceAndLaterDeclarationsCanCancelPageBreaks(): void
    {
        $html = '<style>p {break-before: page} #one {break-after: page}</style>'
            .'<p id="one" style="break-after:auto">A</p>'
            .'<p style="break-before:page; break-before: auto; break-after: page">B</p>'
            .'<p style="break-after: page">C</p>';
        $pages = $this->layout($html);
        self::assertCount(2, $pages);
        self::assertSame(['A', 'B'], array_column($pages[0], 'text'));
        self::assertSame(['C'], array_column($pages[1], 'text'));
    }

    public function testNestedWidthsRestoreTheParentAndSurvivePagination(): void
    {
        $html = '<div style="margin-left: 12px; padding-right: 12px">Start'
            .'<p style="padding-left: 24px; margin-right: 24px">one two three</p>1234567890</div>End';
        $pages = $this->layout($html, new Paper(120, 40, 0));
        self::assertSame([['Start', 'one'], ['two', 'three'], ['1234567890', 'End']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([12, 36, 36, 36, 12, 0], array_column(array_merge(...$pages), 'leftPx'));
        self::assertSame($pages[0][1]->paragraph, $pages[1][1]->paragraph);
    }

    public function testFixedAndMinimumHeightsReserveSpaceEvenWithoutText(): void
    {
        $html = '<div style="height: 27px">A</div><div style="min-height: 8px"></div>'
            .'<p>B</p><div style="min-height: 26px">C</div><p>D</p>';
        $pages = $this->layout($html, new Paper(120, 80, 0));
        self::assertSame([14, 49], array_column($pages[0], 'baselinePx'));
        self::assertSame([14, 40], array_column($pages[1], 'baselinePx'));
    }

    public function testTheFirstChildCanMoveASizedBlockToTheNextPage(): void
    {
        foreach (['height', 'min-height'] as $property) {
            $html = 'Intro<div style="'.$property.': 40px"><div><p style="break-before: page">Chapter</p></div></div>End';
            $pages = $this->layout($html);
            self::assertCount(2, $pages);
            self::assertSame(['Intro'], array_column($pages[0], 'text'));
            self::assertSame(['Chapter', 'End'], array_column($pages[1], 'text'));
            self::assertSame([14, 54], array_column($pages[1], 'baselinePx'));
        }
    }

    public function testBreakAfterAnEmptyChildFollowsTheReservedSpace(): void
    {
        foreach (['height', 'min-height'] as $property) {
            $html = '<div style="'.$property.':40px; background:yellow"><p style="break-after:page"></p></div>B';
            $pages = $this->layout('A'.$html);
            self::assertCount(2, $pages);
            self::assertSame(['A'], array_column($pages[0], 'text'));
            self::assertEquals(new Rectangle('ffff00', 0, 20, 120, 40), $pages[0][1]);
            self::assertSame(['B'], array_column($pages[1], 'text'));
            self::assertSame([14], array_column($pages[1], 'baselinePx'));

            $pages = $this->layout($html);
            self::assertCount(2, $pages);
            self::assertEquals([new Rectangle('ffff00', 0, 0, 120, 40)], $pages[0]);
            self::assertSame(['B'], array_column($pages[1], 'text'));
        }
    }

    public function testReservedSpaceKeepsItsIncomingAndOutgoingBreaksSeparate(): void
    {
        $html = '<p style="break-after:page">A</p><div style="min-height:40px; background:yellow">'
            .'<div><p style="break-after:page"></p></div><p></p></div>B';
        $pages = $this->layout($html);
        self::assertCount(3, $pages);
        self::assertSame(['A'], array_column($pages[0], 'text'));
        self::assertEquals([new Rectangle('ffff00', 0, 0, 120, 40)], $pages[1]);
        self::assertSame(['B'], array_column($pages[2], 'text'));

        $pages = $this->layout('A<div style="height:40px"><p style="break-before:page"></p></div>B');
        self::assertSame(['A'], array_column($pages[0], 'text'));
        self::assertSame([54], array_column($pages[1], 'baselinePx'));
    }

    public function testAutomaticDimensionsCanReplaceFixedDimensions(): void
    {
        $html = "<style>p\f{\fwidth:48px; height:40px\f} p {width:auto; height:auto}</style><p>123456</p>End";
        $pages = $this->layout($html);
        self::assertSame(['123456', 'End'], array_column($pages[0], 'text'));
        self::assertSame([14, 34], array_column($pages[0], 'baselinePx'));
    }

    public function testMinimumHeightCountsContentOnBothSidesOfABreak(): void
    {
        $pages = $this->layout('<div style="min-height:60px">A<p style="break-before:page">B</p></div>End');
        self::assertSame(['A'], array_column($pages[0], 'text'));
        self::assertSame(['B', 'End'], array_column($pages[1], 'text'));
        self::assertSame([14, 54], array_column($pages[1], 'baselinePx'));
    }

    public function testAvoidanceKeepsTheLinesOnEitherSideOfTheBoundaryTogether(): void
    {
        foreach ([
            '<p style="break-after: avoid">C<br>D</p><p>E<br>F</p>',
            '<p>C<br>D</p><div><p style="break-before: avoid-page">E<br>F</p></div>',
        ] as $blocks) {
            $pages = $this->layout('A<br>B'.$blocks);
            self::assertSame(['A', 'B', 'C'], array_column($pages[0], 'text'));
            self::assertSame(['D', 'E', 'F'], array_column($pages[1], 'text'));
            self::assertSame([14, 34, 54], array_column($pages[1], 'baselinePx'));
        }
    }

    public function testBackgroundFollowsTheLastLineWhenItMovesWithABorderedBlock(): void
    {
        $html = '<p>A<br>B</p><div style="background:green"><p style="break-after:avoid">C<br>D</p>'
            .'<p style="border:solid red 2px; height:30px">E</p></div><p>F</p>';
        $pages = $this->layout($html);
        self::assertCount(2, $pages);
        self::assertSame(['A', 'B', 'C'], array_column($pages[0], 'text'));
        self::assertSame(['D', 'E', 'F'], array_column($pages[1], 'text'));
        self::assertEquals(new Rectangle('008000', 0, 40, 120, 20), $pages[0][2]);
        self::assertEquals(new Rectangle('008000', 0, 0, 120, 54), $pages[1][0]);
        self::assertSame([14, 36, 68], array_column($pages[1], 'baselinePx'));
    }

    public function testAvoidanceChainsIncludeSizedBlocksAndRespectForcedBreaks(): void
    {
        $html = 'A<br>B<div><p style="break-after: avoid">C</p></div>'
            .'<div style="height:30px; break-after:avoid-page">D</div><p>E</p>'
            .'<p style="break-before:page; break-after:page">F</p><p style="break-before:avoid">G</p>';
        $pages = $this->layout($html);
        self::assertSame([['A', 'B'], ['C', 'D', 'E'], ['F'], ['G']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([14, 34, 64], array_column($pages[1], 'baselinePx'));
    }

    public function testAvoidInsideMovesWrappedLinesButNotAcrossForcedBreaks(): void
    {
        $html = 'A<br>B<p style="width:48px; break-inside: avoid">One Two Three</p>'
            .'<div style="break-inside:avoid-page">C<p style="break-before:page">D</p></div>';
        $pages = $this->layout($html);
        self::assertSame([['A', 'B'], ['One', 'Two', 'Three', 'C'], ['D']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    public function testOversizedAvoidanceGroupsCanSplitWithoutLosingParagraphs(): void
    {
        $html = '<p style="break-inside:avoid">A<br>B<br>C<br>D<br>E</p>';
        $paper = new Paper(120, 40, 0);
        $pages = $this->layout($html, $paper);
        self::assertSame([['A', 'B'], ['C', 'D'], ['E']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame(1, substr_count(Pdf::html($html, $paper)->output(), '/S /P '));
    }

    public function testAnOversizedGroupStillHonorsNestedAvoidance(): void
    {
        foreach ([
            '<p style="break-inside:avoid">D<br>E</p>',
            '<p style="break-after:avoid">D</p><p>E</p>',
            '<p>D</p><p style="break-before:avoid-page">E</p>',
        ] as $child) {
            $pages = $this->layout('<div style="break-inside:avoid">A<br>B<br>C'.$child.'</div>');
            self::assertCount(2, $pages);
            self::assertSame(['A', 'B', 'C'], array_column($pages[0], 'text'));
            self::assertSame(['D', 'E'], array_column($pages[1], 'text'));
            self::assertSame([14, 34], array_column($pages[1], 'baselinePx'));
        }
    }

    public function testForcedBreakWinsInsideNestedAvoidanceGroups(): void
    {
        $html = '<div style="break-inside:avoid"><div style="break-inside:avoid-page">'
            .'<p style="break-after:avoid">A</p><p style="break-before:page">B</p></div></div>';
        $pages = $this->layout($html);
        self::assertSame([['A'], ['B']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    public function testAvoidanceCanGiveWayButAFixedHeightCannotSplit(): void
    {
        $html = '<p style="break-after:avoid">Intro</p>'
            .'<div style="border:2px solid red"><div style="height:40px">A<br>B</div></div>';
        $pages = $this->layout($html, new Paper(120, 62, 0));
        self::assertCount(2, $pages);
        self::assertSame(['Intro'], array_column($pages[0], 'text'));
        self::assertSame(['A', 'B'], array_column($pages[1], 'text'));
        self::assertSame([16, 36], array_column($pages[1], 'baselinePx'));
    }

    public function testFixedHeightAndEnclosingBordersMustFitTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->layout('<div style="border:2px solid red"><div style="height:40px">A<br>B</div></div>',
            new Paper(120, 42, 0));
    }

    public function testNestedBlocksPaintBehindTextAndExcludeMargins(): void
    {
        $html = '<body style="background:blue"><div style="margin:0 6px; padding:0 4px; width:48px; '
            .'border:2px solid red; background:yellow"><p style="background:#3366cc">123456</p></div>End';
        $pdf = Pdf::html($html, new Paper(140, 100, 10))->output();
        self::assertStringContainsString("1.000000 0.000000 0.000000 rg\n12.00 66.00 45.00 1.50 re f", $pdf);
        self::assertStringContainsString('12.00 34.50 45.00 1.50 re f', $pdf);
        self::assertStringContainsString('12.00 36.00 1.50 30.00 re f', $pdf);
        self::assertStringContainsString('55.50 36.00 1.50 30.00 re f', $pdf);
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n13.50 36.00 42.00 30.00 re f", $pdf);
        self::assertStringContainsString("0.200000 0.400000 0.800000 rg\n16.50 36.00 36.00 30.00 re f", $pdf);
        self::assertMatchesRegularExpression('~0.000000 0.000000 1.000000 rg.*42.00 30.00 re f.*36.00 30.00 re f.* /MCID 0~s', $pdf);
        self::assertStringContainsString('16.50 55.50 Tm <3132333435> Tj', $pdf);
        self::assertStringContainsString('16.50 40.50 Tm <36> Tj', $pdf);
        self::assertStringContainsString('7.50 24.00 Tm <456e64> Tj', $pdf);
        self::assertSame(2, substr_count($pdf, '/S /P '));
    }

    public function testBordersAndBackgroundsContinueAcrossPageBreaks(): void
    {
        $pdf = Pdf::html('<p style="border:2px solid #ff0000; background:yellow">A<br>B<br>C</p>',
            new Paper(120, 44, 0))->output();
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf, $streams);
        self::assertCount(2, $streams[1]);
        self::assertStringContainsString('0.00 31.50 90.00 1.50 re f', $streams[1][0]);
        self::assertStringContainsString('1.50 1.50 87.00 30.00 re f', $streams[1][0]);
        self::assertStringContainsString('1.50 18.00 87.00 15.00 re f', $streams[1][1]);
        self::assertStringContainsString('0.00 16.50 90.00 1.50 re f', $streams[1][1]);
        self::assertSame(2, substr_count($pdf, '90.00 1.50 re f'));
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertSame(2, substr_count($pdf, '/Type /MCR '));
    }

    public function testFirstFragmentFitsBesideEarlierContentWithoutTheBottomBorder(): void
    {
        $pages = $this->layout('A<div style="border:30px solid red">B<br>C</div>', new Paper(120, 70, 0));
        self::assertCount(2, $pages);
        self::assertSame(['A', 'B'], array_column($pages[0], 'text'));
        self::assertSame([14, 64], array_column($pages[0], 'baselinePx'));
        self::assertSame(['C'], array_column($pages[1], 'text'));
        self::assertSame([14], array_column($pages[1], 'baselinePx'));
        self::assertContainsEquals(new Rectangle('ff0000', 0, 20, 120, 30), $pages[0]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 20, 120, 30), $pages[1]);
    }

    public function testNestedBordersFitExactlyOnSeparateFragments(): void
    {
        $html = '<div style="border:10px solid red"><div style="border:25px solid blue">A<br>B</div></div>';
        $pages = $this->layout($html, new Paper(120, 55, 0));
        self::assertCount(2, $pages);
        self::assertSame(['A'], array_column($pages[0], 'text'));
        self::assertSame(['B'], array_column($pages[1], 'text'));
        self::assertSame([49], array_column($pages[0], 'baselinePx'));
        self::assertSame([14], array_column($pages[1], 'baselinePx'));
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 120, 10), $pages[0]);
        self::assertContainsEquals(new Rectangle('0000ff', 10, 10, 100, 25), $pages[0]);
        self::assertContainsEquals(new Rectangle('0000ff', 10, 20, 100, 25), $pages[1]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 45, 120, 10), $pages[1]);
    }

    public function testTwoBordersCanExceedThePageHeightOnlyWhenSplit(): void
    {
        $paper = new Paper(120, 45, 0);
        $pages = $this->layout('<div style="border:25px solid red">A<br>B</div>', $paper);
        self::assertSame([['A'], ['B']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));

        $this->expectException(InvalidArgumentException::class);
        $this->layout('<div style="border:25px solid red"></div>', $paper);
    }

    public function testEmptyBorderedBlocksReserveSpaceWithoutAddingTextOrAnInteriorFill(): void
    {
        $html = '<style>div { border: 4px solid green !important }</style>'
            .'<div style="height:12px; border: 1px solid black"></div>End';
        $pdf = Pdf::html($html, new Paper(120, 80, 0))->output();
        self::assertSame(4, substr_count($pdf, '/Artifact BMC'));
        self::assertStringContainsString('0.000000 0.501961 0.000000 rg', $pdf);
        self::assertStringContainsString('0.00 34.50 Tm <456e64> Tj', $pdf);
        self::assertSame(1, substr_count($pdf, '/S /P '));
    }

    public function testCssCommentsAreNotTextOrMarkupAndSelectorsDoNotInsertWhitespace(): void
    {
        $html = '<style>/* <td> */ P { WIDTH: /* note */ 48PX }</style><p>12<span>34</span>56</p>';
        self::assertSame(['12345', '6'], array_column($this->layout($html)[0], 'text'));
    }

    public function testHexBorderColorsStartANewTokenWithoutWhitespace(): void
    {
        $expected = $this->layout('<p style="border:2px solid red">Text</p>');
        foreach ([
            '<p style="border:2px solid/**/#ff0000">Text</p>',
            '<p style="border:2px solid#ff0000">Text</p>',
            '<style>p {border: 2px/**/#ff0000 solid}</style><p>Text</p>',
            '<style>p {border: solid 2px#ff0000}</style><p>Text</p>',
            '<p style="border:#ff0000 solid 2px">Text</p>',
        ] as $html) {
            self::assertEquals($expected, $this->layout($html));
        }
    }

    public function testCommentsInCompoundSelectorsAreNotTreatedAsWhitespace(): void
    {
        $html = '<style>p/**/.note { width: 48px } p/*},*//**/./**/note/**/#item { margin-left: 4px }'
            .' p { width: 96px; margin-left: 0 }</style>'
            .'<p class=note id=item>123456</p><p>123456</p>';
        $pages = $this->layout($html);
        self::assertSame(['12345', '6', '123456'], array_column($pages[0], 'text'));
        self::assertSame([4, 4, 0], array_column($pages[0], 'leftPx'));
    }

    public function testACommentBeforeADotSeparatesLengthsButKeepsCompoundSelectorsTogether(): void
    {
        $html = '<style>@page { size: 2in/**/.5in; margin: 0 }'
            .'.part1/**/.note { margin: 0/**/.25in }</style><p class="part1 note">Text</p>';
        $pdf = Pdf::html($html);
        self::assertEquals(new Paper(192, 48, 0), $pdf->paper);
        self::assertStringContainsString('18.00 25.50 Tm <54657874> Tj', $pdf->output());
    }

    #[DataProvider('unsupportedStyles')]
    public function testUnsupportedStylesFailRatherThanChangingTheOutputSilently(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(120, 80, 0));
    }

    public static function unsupportedStyles(): iterable
    {
        yield ['<style>.missing { display: grid }</style>Text'];
        yield ['<style>p { width: 20%%; width: 40px }</style>Text'];
        yield ['<style>@media (color: 1.5) { p { width: 40px } }</style>Text'];
        yield ['<style>p { width: 40px } junk</style>Text'];
        yield ['<style>p { height: 2px }</style><p>Text</p>'];
        yield ['<style>p { width: 40px }</style><td>Text</td>'];
        yield ['<style>p { width: 40px }'];
        yield ['<style>p, { width: 40px }</style>Text'];
        yield ['<style>div >> p { width: 40px }</style>Text'];
        yield ['<style>div/**/p { width: 48px }</style>Text'];
        yield ['<style>.note/**/p { width: 48px }</style>Text'];
        yield ['<style>d/**/iv { width: 48px }</style>Text'];
        yield ['<style>.no/**/te { width: 48px }</style>Text'];
        yield ['<style>#/**/item { width: 48px }</style>Text'];
        yield ['<style>p { wid/**/th: 48px }</style>Text'];
        yield ['<p style="width: 48/**/px">Text</p>'];
        yield ['<style>.note { width: 40px }</style><span class=note>Text</span>'];
        yield ['<style>@page { size: 90px 70px; margin: 35px }</style>Text'];
        yield ['<style>@page { min-width: none }</style>Text'];
        yield ['<style>body { background: url(test.png) }</style>Text'];
        yield ['<style>p { margin-left: 5px !urgent }</style>Text'];
        yield ['<div style="height: 81px"></div>'];
        yield ['<div style="min-height: -1px"></div>'];
        yield ['<div style="width: 9px">Text</div>'];
        yield ['<div style="width: 120px; padding-left: 1px">Text</div>'];
        yield ['<div style="width: 48px"><p style="width: 49px">Text</p></div>'];
        yield ['<div style="height: 20px">A<br>B</div>'];
        yield ['<div style="height: 80px">A<p style="break-before:page">B</p></div>'];
        yield ['<style>@page {size: 19201px}</style>Text'];
        yield ['<style>body {background: #ff0ag}</style>Text'];
        yield ['<style>html {background-color: red}</style><p>Text</p>'];
        yield ['<style>head {border: 2px solid red}</style>Text'];
        yield ['<p style="border: 2px wavy red">Text</p>'];
        yield ['<p style="border: 2px solid #f00a green">Text</p>'];
        yield ['<p style="border: 2px solid#ff/**/0000">Text</p>'];
        yield ['<p style="border: 2px #ff0000solid">Text</p>'];
        yield ['<p style="border: 2pxsolid #ff0000">Text</p>'];
        yield ['<p style="border: 2px solid red blue">Text</p>'];
        yield ['<p style="border: 2px solid red; width: 117px">Text</p>'];
        yield ['<p style="border: 2px solid red; height: 77px">Text</p>'];
        yield ['<p style="border: 30px solid red; min-height: 21px">A<br>B</p>'];
        yield ['<p style="border: 31px solid red">Text</p>'];
        yield ['<p style="break-inside: page">Text</p>'];
        yield ['<p style="break-after: avoid-column">Text</p>'];
    }

    private function layout(string $html, Paper $paper = new Paper(120, 80, 0)): array
    {
        $flow = Flow::read($html, $paper);

        return iterator_to_array(TextLayout::pages($flow));
    }
}
