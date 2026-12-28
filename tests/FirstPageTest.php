<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FirstPageTest extends TestCase
{
    public function testSheetSizesAndHalfWidthBlocksInUpstreamTestsAndReferences(): void
    {
        foreach (['004' => 100, '005' => 500] as $number => $side) {
            foreach (['-print', '-print-ref'] as $suffix) {
                $pdf = $this->upstream('page-size-'.$number.$suffix);
                $later = new Paper(320, 200, 0);
                self::assertEquals([new Paper($side, $side, 0), $later, $later], $pdf->papers);
                self::assertSame($pdf->papers[0], $pdf->paper);
                $box = $side === 100 ? '75.00 75.00' : '375.00 375.00';
                self::assertStringContainsString('/MediaBox [0 0 '.$box.']', $pdf->output());
                self::assertSame(2, substr_count($pdf->output(), '/MediaBox [0 0 240.00 150.00]'));
                $streams = $this->streams($pdf);
                self::assertCount(3, $streams);
                $first = $side === 100 ? '37.50 75.00' : '187.50 375.00';
                self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n0.00 0.00 ".$first.' re f', $streams[0]);
                self::assertStringContainsString("0.000000 1.000000 1.000000 rg\n0.00 0.00 120.00 150.00 re f", $streams[1]);
                self::assertStringContainsString("1.000000 0.752941 0.796078 rg\n0.00 0.00 120.00 150.00 re f", $streams[2]);
                foreach ($streams as $index => $stream) {
                    self::assertSame(1, substr_count($stream, ' re f'));
                    preg_match_all('/<([0-9a-f]*)> Tj/', $stream, $text);
                    self::assertSame(['first page', 'second page', 'third page'][$index], hex2bin(implode('', $text[1])));
                }
            }
        }
    }

    public function testBothSheetsOfTheUpstreamOrientationCases(): void
    {
        $portrait = new Paper(288, 480, 48);
        $landscape = new Paper(480, 288, 48);
        foreach (['001', '002', '003'] as $number) {
            $pdf = $this->upstream('page-rule-specificity-'.$number.'-print');
            $firstLandscape = $number === '003';
            self::assertEquals($firstLandscape ? [$landscape, $portrait] : [$portrait, $landscape], $pdf->papers);
            $streams = $this->streams($pdf);
            self::assertCount(2, $streams);
            self::assertStringContainsString('36.00 313.50 Tm <'.bin2hex('Portrait').'>', $streams[$firstLandscape ? 1 : 0]);
            self::assertStringContainsString('36.00 169.50 Tm <'.bin2hex('Landscape').'>', $streams[$firstLandscape ? 0 : 1]);
        }
    }

    public function testGenericImportantMarginsBeatNormalFirstPageRulesButLoseTies(): void
    {
        $html = '<style>@PAGE:FIRST { margin: 10%; margin-left: 12px !important; size: auto }'
            .'@page { size: 400px 200px; margin: 20px; margin-left: 4px !important; margin-top: 6px !important }'
            .'@media print { @page :first { margin-bottom: 1em } }'
            .'@media (width: 100px) { @page:first { size: 50px !important; margin-right: 5px } }'
            .'@media screen { @page :first { margin: 0 !important } }</style>A<p style="break-before:page">B</p>';
        $pdf = Pdf::html($html, new Paper(100, 160, 1));
        self::assertEquals([new Paper(100, 160, 0, 6, 5, 16, 12), new Paper(400, 200, 0, 6, 20, 20, 4)], $pdf->papers);
    }

    public function testPercentageMarginsAndBodyBackgroundUseEachSheetsOrientedDimensions(): void
    {
        $html = '<style>@page { size: landscape; margin: 10% } @page :first { size: portrait }'
            .'body { background: blue } div:first-of-type { break-after: page } div { break-after: auto }</style>'
            .'<p>A</p><div>B</div><div>C</div><div>D</div>';
        $pdf = Pdf::html($html, new Paper(100, 200, 0));
        self::assertEquals([new Paper(100, 200, 0, 20, 10, 20, 10), new Paper(200, 100, 0, 10, 20, 10, 20)], $pdf->papers);
        [$first, $second] = $this->streams($pdf);
        self::assertStringContainsString('7.50 15.00 60.00 120.00 re f', $first);
        self::assertStringContainsString('7.50 124.50 Tm <41>', $first);
        self::assertStringContainsString('7.50 109.50 Tm <42>', $first);
        self::assertStringContainsString('15.00 7.50 120.00 60.00 re f', $second);
        self::assertStringContainsString('15.00 57.00 Tm <43>', $second);
        self::assertStringContainsString('15.00 42.00 Tm <44>', $second);
    }

    public function testBothFragmentsOfANestedParagraphUseTheirOwnWidth(): void
    {
        $html = '<style>@page { size: 196px 42px; margin: 0 } @page :first { size: 100px 22px }</style>'
            .'<div style="border: 2px solid blue"><p style="width: 50%; background: yellow">123456789012345</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([0, 1], array_keys($pages));
        self::assertSame(['12345'], array_column($pages[0], 'text'));
        self::assertSame(['6789012345'], array_column($pages[1], 'text'));
        self::assertContainsEquals(new Rectangle('ffff00', 2, 2, 48, 20), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 2, 0, 96, 20), $pages[1]);
        self::assertContainsEquals(new Rectangle('0000ff', 0, 0, 100, 2), $pages[0]);
        self::assertContainsEquals(new Rectangle('0000ff', 0, 20, 196, 2), $pages[1]);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertSame(2, substr_count($pdf, '/Type /MCR '));
    }

    public function testChangingWidthPreservesSpacesWordsAndExplicitBlankLines(): void
    {
        $html = '<style>@page { size: 48px 40px; margin: 0 } @page:first { size: 96px 20px }</style>'
            .'<p>One   two three  <span>four</span> five<br><br>Six</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['One two'], ['three', 'four'], ['five', ''], ['Six']],
            array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        $lines = array_merge(...$pages);
        self::assertSame([true, true, true, true, false, false], array_column($lines, 'spaceAfter'));
        self::assertCount(1, array_unique(array_column($lines, 'paragraph')));
    }

    public function testAnEmptyCoverAndAnAvoidedGroupCanBothPrecedeAWiderBlock(): void
    {
        $style = '<style>@page { size: 144px 60px; margin: 0 } @page:first { size: 48px 40px }</style>';
        foreach (['<div style="height:40px"></div>', '<p style="break-after:page">A</p>'] as $cover) {
            $pdf = Pdf::html($style.$cover.'<div style="width:144px">123456789012345</div>');
            self::assertCount(2, $pdf->papers);
            self::assertStringContainsString('0.00 34.50 Tm <'.bin2hex('123456789012345').'>', $this->streams($pdf)[1]);
        }
        $html = $style.'A<p style="break-inside: avoid">1234567890</p>B';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['A'], array_column($pages[0], 'text'));
        self::assertSame(['1234567890', 'B'], array_column($pages[1], 'text'));
    }

    public function testNestedRowsAreValidatedAtTheWidthOfTheirDestination(): void
    {
        $style = '<style>@page { size: 192px 60px; margin: 0 } @page:first { size: 48px 20px }</style>';
        foreach (['width: 100px', 'height: 20px', 'width: 50%; height: 20px'] as $rule) {
            $html = $style.'<div style="background:green">A<div style="'.$rule.'">123456789</div></div>';
            $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
            self::assertSame(['A'], array_column($pages[0], 'text'));
            self::assertSame(['123456789'], array_column($pages[1], 'text'));
            self::assertContainsEquals(new Rectangle('008000', 0, 0, 48, 20), $pages[0]);
            self::assertContainsEquals(new Rectangle('008000', 0, 0, 192, 20), $pages[1]);
        }
    }

    public static function emptyDescendants(): iterable
    {
        $empty = '<div style="width:96px"></div>';
        yield 'before text' => ['<div style="height:20px">'.$empty.'B</div>'];
        yield 'after text' => ['<div style="height:20px">B'.$empty.'</div>'];
        yield 'only child' => ['<div style="min-height:20px">'.$empty.'</div>'];
        yield 'inside empty wrappers' => ['<div style="border:2px solid red"><div>'.$empty.'</div></div>'];
        yield 'inside a block with automatic height' => ['<div><div>'.$empty.'</div>B</div>'];
    }

    #[DataProvider('emptyDescendants')]
    public function testEmptyChildrenMoveWithTheirParentToAWiderSheet(string $block): void
    {
        $style = '<style>@page { size:192px 60px; margin:0 } @page:first { size:48px 20px }</style>';
        $pdf = Pdf::html($style.'A'.$block);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($style.'A'.str_replace('width:96px', 'width:40px', $block))->output(), $pdf->output());
    }

    #[DataProvider('emptyDescendants')]
    public function testEmptyChildrenMustFitTheNarrowerSheetTheirParentMovesTo(string $block): void
    {
        $style = '<style>@page { size:48px 60px; margin:0 } @page:first { size:192px 20px }</style>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html($style.'A'.$block);
    }

    public function testEmptyChildrenStayWithTheirOwnFragmentOfASplitBlock(): void
    {
        $style = '<style>@page { size:48px 60px; margin:0 } @page:first { size:192px 20px }</style>';
        $empty = '<div style="width:96px"></div>';
        $html = $style.'<div style="background:green">'.$empty.'A'.$empty.'B</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['A'], ['B']], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertContainsEquals(new Rectangle('008000', 0, 0, 192, 20), $pages[0]);
        self::assertContainsEquals(new Rectangle('008000', 0, 0, 48, 20), $pages[1]);
    }

    public function testAvoidingASplitCanMoveAnEmptyChildWithARowThatInitiallyFits(): void
    {
        $style = '<style>@page { size:192px 60px; margin:0 } @page:first { size:48px 40px }</style>';
        $html = $style.'A<div style="break-inside:avoid">B<div style="width:96px"></div>C</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['A'], ['B', 'C']], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testBottomBordersCanMoveAWideBlockToTheSecondSheet(): void
    {
        $style = '<style>@page { size:192px 60px; margin:0 } @page:first { size:48px 42px }</style>';
        $html = $style.'A<div style="border:2px solid red;width:96px">B</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['A'], ['B']], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertCount(1, $pages[0]);
        self::assertCount(5, $pages[1]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 100, 2), $pages[1]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 22, 100, 2), $pages[1]);
        self::assertSame([16], array_column($pages[1], 'baselinePx'));
    }

    public function testRetryingAWideBlockDoesNotRetainAnExceptionTracePerLine(): void
    {
        $html = '<style>@page { size:192px 5120px; margin:0 } @page:first { size:48px 5120px }</style>'
            .'A'.str_repeat('<div>', 48).'<div style="width:96px;break-inside:avoid">'
            .str_repeat('B<br>', 256).'</div>'.str_repeat('</div>', 48);
        $flow = Flow::read($html, new Paper());
        $before = memory_get_usage();
        $pages = TextLayout::pages($flow);
        $first = $pages->current();
        $allocated = memory_get_usage() - $before;

        self::assertSame(['A'], array_column($first, 'text'));
        self::assertLessThan(4 * 1024 * 1024, $allocated);
        $pages->next();
        self::assertSame(array_fill(0, 256, 'B'), array_column($pages->current(), 'text'));
        $pages->next();
        self::assertFalse($pages->valid());
    }

    public function testTheWholeBorderedBlockMovesWhenOnlyTheWiderSheetCanHoldIt(): void
    {
        foreach ([['B<br>C', 'B', 'C'], ['12345678901', '1234567890', '1']] as [$body, $first, $second]) {
            $html = '<style>@page:first { size:48px 42px }</style>A<div style="width:96px;border:2px solid red">'
                .$body.'</div>';
            $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(100, 100, 0))));

            self::assertCount(2, $pages);
            self::assertCount(1, $pages[0]);
            self::assertSame(['A'], array_column($pages[0], 'text'));
            self::assertSame([$first, $second], array_column($pages[1], 'text'));
            self::assertSame([16, 36], array_column($pages[1], 'baselinePx'));
            self::assertCount(6, $pages[1]);
            self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 100, 2), $pages[1]);
            self::assertContainsEquals(new Rectangle('ff0000', 0, 42, 100, 2), $pages[1]);
            self::assertContainsEquals(new Rectangle('ff0000', 0, 2, 2, 40), $pages[1]);
            self::assertContainsEquals(new Rectangle('ff0000', 98, 2, 2, 40), $pages[1]);
        }
    }

    public function testAWideBlockCanStartOnTheSecondSheetEvenIfItsRowsCannotStayTogether(): void
    {
        foreach (['B', 'BB'] as $text) {
            $html = '<style>@page:first { size:48px 40px } @page { size:192px 20px }</style>'
                .'A<div style="break-inside:avoid;width:96px">'.$text.'<div>C</div></div>';
            $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(100, 100, 0))));

            self::assertSame([['A'], [$text], ['C']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        }
    }

    public function testAWidthErrorStillAppliesWhenBothBordersFitOnTheCover(): void
    {
        $style = '<style>@page { size:192px 60px; margin:0 } @page:first { size:48px 44px }</style>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html($style.'A<div style="border:2px solid red;width:96px">B</div>');
    }

    public function testABlockCanSplitAcrossNarrowerSheetsAfterTheCover(): void
    {
        $style = '<style>@page { size: 48px 22px; margin: 0 } @page:first { size: 192px 20px }</style>';
        $html = $style.'A<p style="border:2px solid red">12345678</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['A'], ['1234'], ['5678']], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 48, 2), $pages[1]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 20, 48, 2), $pages[2]);
    }

    public function testEmptyAndSinglePageDocumentsOnlyExposeTheirFirstPaper(): void
    {
        foreach (['', 'X', '<p style="break-after:page">Y</p>'] as $body) {
            $pdf = Pdf::html('<style>@page :first { size: 96px 40px; margin: 0 }</style>'.$body);
            self::assertEquals([new Paper(96, 40, 0)], $pdf->papers);
            self::assertSame(1, substr_count($pdf->output(), '/MediaBox'));
        }
    }

    public function testPercentageWidthsFollowTheCascadeAndTheParentContentWidth(): void
    {
        $html = '<style>p { width: 50% } p { width: 40px } p/**/:first-of-type { width: 50% }</style>'
            .'<div style="width:96px; padding-left:10px"><p>12345</p><p>12345</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['12345', '1234', '5'], array_column($pages[0], 'text'));
    }

    public function testAvoidanceCanYieldWhenMovingABlockWouldOverflowTheNarrowerSheet(): void
    {
        $style = '<style>@page { size: 48px 40px; margin: 0 } @page:first { size: 96px 40px }</style>';
        foreach (['height:20px', 'width:96px'] as $rule) {
            $html = $style.'A<p style="'.$rule.'; break-after:avoid">123456</p>C';
            $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
            self::assertSame([['A', '123456'], ['C']], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        }
    }

    public function testAvoidanceCanUseTheExtraWidthOfAShorterSecondSheet(): void
    {
        $style = '<style>@page { size: 96px 20px; margin: 0 } @page:first { size: 48px 40px }</style>';
        $html = $style.'A<p style="break-inside:avoid">1234567890</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['A'], ['1234567890']], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testANestedAvoidanceRuleCanStillHoldWhenTheOuterBlockWillNotFit(): void
    {
        $style = '<style>@page { size:120px 60px; margin:0 } @page:first { size:160px 80px }</style>';
        $html = $style.'A<div style="break-inside:avoid">B<br>C<p style="break-inside:avoid">D<br>E</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['A', 'B', 'C'], ['D', 'E']], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testAnEmptyBlockBeforeTheBreakKeepsTheFirstSheetsWidth(): void
    {
        $style = '<style>@page { size: 48px 40px; margin: 0 } @page:first { size: 96px 40px }</style>';
        $pdf = Pdf::html($style.'A<div style="width:96px; break-after:page"></div>B');
        self::assertSame(Pdf::html($style.'A<div style="break-after:page"></div>B')->output(), $pdf->output());
        self::assertCount(2, $pdf->papers);
    }

    public function testAnEmptyBlockAfterAForcedBreakUsesTheNextSheetOnlyIfItExists(): void
    {
        $style = '<style>@page { size: 96px 40px; margin: 0 } @page:first { size: 48px 40px }</style>';
        $empty = 'A<div style="width:96px;break-before:page"></div>';
        self::assertSame(Pdf::html($style.'A<p style="break-before:page">B</p>')->output(), Pdf::html($style.$empty.'B')->output());
        self::assertCount(1, Pdf::html($style.'A<div style="break-before:page"></div>')->papers);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($style.$empty);
    }

    public function testGalleyRoundsPercentageMarginsSeparatelyForEachSheet(): void
    {
        $style = '<style>@page { margin: 10% } @page:first { size: 100px }</style>';
        $first = new Paper(100, 100, 10);
        self::assertEquals([$first], Pdf::html($style.'A')->papers);
        self::assertEquals([$first, new Paper(816, 1056, 0, 106, 82, 106, 82)],
            Pdf::html($style.'A<p style="break-before:page">B</p>')->papers);
    }

    public function testViewportUnitsStayRelativeToTheFirstSheetOnLaterPages(): void
    {
        $style = '<style>@page { size:192px 100px; margin:0 } @page:first { size:120px 60px; margin:10px }</style>';
        $relative = $style.'A<p style="break-before:page; background:red; width:50vw; height:100vh">B</p>';
        $absolute = $style.'A<p style="break-before:page; background:red; width:50px; height:40px">B</p>';
        self::assertSame(Pdf::html($absolute)->output(), Pdf::html($relative)->output());
    }

    #[DataProvider('invalidStyles')]
    public function testInvalidGeometryAndUnsupportedSelectorsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(100, 100, 0));
    }

    public static function invalidStyles(): iterable
    {
        yield ['<style>@page :first { size: 0 }</style>'];
        yield ['<style>@page :first { size: portrait 10px }</style>'];
        yield ['<style>@page :first { margin: 50% }</style>'];
        yield ['<style>@page :first { size: 30px 19px }</style>'];
        yield ['<style>@page :first-of-type { margin: 0 }</style>'];
        yield ['<style>@page : first { margin: 0 }</style>'];
        yield ['<style>div :first-of-type > { width: 10px }</style>'];
        yield ['<p style="width:33.3%">X</p>'];
        yield ['<p style="width:100%; padding-left:1px">X</p>'];
        yield ['<p style="height:-50%">X</p>'];
        yield ['<style>@page:first { size: 200px 20px }</style><div style="width:120px">A<br>B</div>'];
        yield ['<style>@page:first { size: 200px 20px }</style>A<p style="width:120px">B</p>'];
        yield ['<style>@page:first { size: 100px 20px } @page { size: 101px 40px }</style><p style="width:50%">123456</p>'];
        yield ['<style>@page:first { size: 48px 20px }</style>A<div style="width:100px"></div>'];
        yield ['<style>@page:first { size: 48px 42px }</style>A<div style="width:97px;border:2px solid red">B<br>C</div>'];
        yield ['<style>@page:first { size: 48px 42px }</style>A<div style="width:97px;border:2px solid red">12345678901</div>'];
        foreach (['B', 'BB'] as $text) {
            yield ['<style>@page:first { size:48px 40px } @page { size:192px 20px }</style>'
                .'A<div style="break-inside:avoid;width:193px">'.$text.'<div>C</div></div>'];
        }
        yield ['<style>@page:first { size: 192px 20px } @page { size:48px 22px }</style>A<p>B</p><div style="height:23px">C</div>'];
    }

    private function upstream(string $name): Pdf
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/'.$name.'.html');
        self::assertIsString($html);

        return Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
    }

    private function streams(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(count($pdf->papers), $streams[1]);

        return $streams[1];
    }
}
