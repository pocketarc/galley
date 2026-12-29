<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class VariablePageHeightTest extends PaginationTestCase
{
    #[TestWith(['A<br>B<br>C', ['AB', 'C']])]
    #[TestWith(['A<br>B<br>C<br>D<br>E<br>F<br>G', ['AB', 'CDE', 'FG']])]
    #[TestWith(['A<p style="width:96px;break-before:avoid;break-after:avoid">H</p>B', ['A', 'HB']])]
    public function testPdfBreaksAfterANarrowCover(string $body, array $expected): void
    {
        $this->assertPdfPages('@page { size:96px 60px; margin:0 } @page :right { height:40px }'
            .'@page :first { width:48px }', $body, $expected);
    }

    public function testAWideBlockStaysOnTheCoverWhenAHalfWidthBlockMovesToTheNextPage(): void
    {
        $this->assertPdfPages('@page { size:48px 40px; margin:0 } @page :first { size:97px 100px }',
            'A<br>B<div style="width:97px;break-after:avoid">C</div>'
            .'<div style="width:50%">D<br>E<br>F</div>', ['ABC', 'DE', 'F']);
    }

    public function testAnEarlyFallbackCannotLeaveAWideBlockOnTheThirdPage(): void
    {
        $this->assertPdfPages('@page { size:48px 40px; margin:0 } @page :first { size:97px 120px }',
            'A<div style="break-inside:avoid">B<br>C<div style="width:97px;break-after:avoid">D</div>'
            .'<div style="width:50%">E<br>F<br>G</div></div>', ['ABCD', 'EF', 'G']);
    }

    #[TestWith(['A<p style="break-after:avoid">H</p>B', ['AH', 'B']])]
    #[TestWith(['A<p style="width:96px;break-before:avoid;break-after:avoid">H</p>B', ['A', 'H', 'B']])]
    public function testHeadingBreaksWhenTheNextSheetCanOnlyFitOneLine(string $body, array $expected): void
    {
        $this->assertPdfPages('@page { size:96px 20px; margin:0 } @page :first { size:48px 40px }',
            $body, $expected);
    }

    #[TestWith([200])]
    #[TestWith([1600])]
    public function testTheParagraphFillsTheCoverWhenItsMinimumHeightEndsOnTheLastLine(int $n): void
    {
        $height = 3 * $n;
        $text = str_repeat('Z', 3 * $n);

        $this->assertPdfPages('html {font-size:2px} @page {size:12px 4px;margin:0} @page :first {size:4px '.$height.'px}',
            '<div style="min-height:'.$height.'px;break-after:avoid">'.$text.'</div>X',
            [$text, 'X']);
    }

    public function testTheNarrowestGlyphsFitOnTheSecondSheetWithADiscardedSpace(): void
    {
        $line = "''''";
        $html = '<style>html { font-size:5px } @page { size:4px 22px; margin:0 }'
            .'@page :right { width:8px } @page :first { width:5px; height:35px }</style>'
            .'A<div style="break-inside:avoid">B<div style="break-inside:avoid;break-after:avoid">'
            .$line.' '.$line.' '.$line.'</div><div style="height:1px"></div></div>';

        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), Font::TimesRoman)));

        self::assertSame([['A', 'B'], [$line, $line, $line]],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([true, true, false], array_column($pages[1], 'spaceAfter'));
    }

    public function testGalleyReportsTheFixedHeightErrorWhenTheLastCoverBreakFails(): void
    {
        $html = '<style>html { font-size:4px } @page { size:6px 10px; margin:0 }'
            .'@page :first { size:5px 20px } @page :right { height:20px }</style>'
            .'ABCDEFGH<div style="width:5px;height:10px;break-before:avoid">ABCDE</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The content exceeds the block's fixed height.");
        Pdf::html($html);
    }

    public function testRewrappedLineCountsPreserveTheWidthErrorBeforeAnUnavailableThirdSheet(): void
    {
        $html = '<style>html { font-size:4px } @page { size:12px 55px; margin:0 }'
            .'@page :right { width:42px } @page :first { width:9px; height:20px }</style>'
            .str_repeat('Z', 48).'<div style="width:15px">Y</div>X<br>Y<br>Z';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html($html);
    }

    public function testAHeadingCanStayOnTheCoverToAvoidTwoExtraSheets(): void
    {
        $rules = '@page { size:96px 80px; margin:0 } @page :right { height:60px } @page :first { height:40px }';
        $body = 'B<br>C<br>D<br>E<br>F<br>G<br>I<div style="height:80px">X</div>';

        $this->assertPdfPages($rules, 'A<p style="break-after:avoid">H</p>'.$body, ['AH', 'BCDE', 'FGI', 'X']);
        $this->assertPdfPages($rules, 'A<p style="break-before:page;break-after:avoid">H</p>'.$body,
            ['A', 'HB', 'C', 'DEFG', 'I', 'X']);
    }

    public function testATieWithTheLastPossibleBreakCanMoveAHeadingToTheNextSheet(): void
    {
        foreach ([48, 96, 192] as $width) {
            $pages = $this->pages('A<p style="break-before:avoid;break-after:avoid">H</p>B<br>C<br>D'
                .'<div style="height:60px">X</div>', '@page :first { width:'.$width.'px }',
                '@page { size:96px 40px; margin:0 } @page :left { height:60px }');

            self::assertSame([
                ['A'], ['H', 'B', 'C'], ['D'], ['X'],
            ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        }
    }

    #[TestWith(['@page :right { height:40px }'])]
    #[TestWith(['@page :first { height:40px }'])]
    public function testARewrapCannotLeaveAWideHeadingOnTheCover(string $height): void
    {
        $pages = $this->pages('A<p style="width:96px;break-before:avoid;break-after:avoid">H</p>B',
            $height.'@page :first { width:48px }', '@page { size:96px 60px; margin:0 }');

        self::assertSame([
            [['A', 0, 14]],
            [['H', 0, 14], ['B', 0, 34]],
        ], $this->lines($pages));
    }

    public function testARewrapCanLeaveTheWideHeadingAloneToHonorTheNextBreak(): void
    {
        $pages = $this->pages('A<p style="width:96px">H</p><p style="break-after:avoid">B</p>C',
            pageRules: '@page { size:96px 40px; margin:0 } @page :first { width:48px }');

        self::assertSame([
            ['A'], ['H'], ['B', 'C'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([800])]
    #[TestWith([3200])]
    public function testNestedAvoidanceLeavesOneLineOnTheThirdSheet(int $n): void
    {
        $height = 3 * $n;
        $first = str_repeat('Z', 3 * $n);
        $second = str_repeat('B', 3 * $n);

        $this->assertPdfPages('html { font-size:2px } @page { size:4px '.$height.'px; margin:0 }'
            .'@page :left { height:'.($height + 1).'px }',
            $first.'<div style="break-before:avoid;break-inside:avoid"><div style="break-inside:avoid">'
            .$second.'BBB</div></div>',
            [$first, $second, 'BBB']);
    }

    #[TestWith(['@page { size:48px 40px; margin:0 } @page :first { size:96px 60px }',
        'A<br>B<br>C<div style="break-before:avoid;width:96px;height:40px">Y</div>'])]
    #[TestWith(['@page { size:48px 60px; margin:0 } @page :right { height:40px } @page :first { width:96px }',
        'A<br>B<br>C<br>D<br>E<div style="width:96px;height:60px">Y</div>'])]
    #[TestWith(['@page { size:10px 20px; margin:0 } @page :first { size:96px 60px }',
        'A<div>12345678901234567890</div><div style="width:20px">Y</div><div style="height:40px">X</div>'])]
    public function testTheWidthErrorSurvivesWhenAnotherCoverBreakFailsOnHeight(string $rules, string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');

        $this->pages($body, pageRules: $rules);
    }

    public function testATallBlockCannotHideAWideGlyphAfterTheCover(): void
    {
        $html = '<style>html { font-size:5px } @page { size:4px 14px; margin:0 }'
            .'@page :first { size:24px 63px }</style>A<div>'.str_repeat('iW ', 30).'<br>B</div>'
            .'<div style="height:28px">X</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The next glyph is wider than the block.');
        Pdf::html($html, font: Font::TimesRoman);
    }

    #[TestWith(['A<br>H<br>B<br>'])]
    #[TestWith(['<div style="break-inside:avoid">A<p style="break-before:avoid">H</p>B</div>'])]
    public function testAnEarlierBreakCanBeRequiredForALaterFixedBlock(string $start): void
    {
        $pages = $this->pages($start.'C<br>D<div style="height:60px">X</div>',
            pageRules: '@page { size:96px 40px; margin:0 } @page :left { height:60px }');

        self::assertSame([
            ['A'], ['H', 'B', 'C'], ['D'], ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testAVeryLongAvoidedBlockNeedsLittleMemoryToPlanTheFirstBreak(): void
    {
        $html = '<style>@page { size:10px 1600px; margin:0 } @page :right { height:2000px }</style>'
            .str_repeat('A', 99).'<p style="break-after:avoid">H</p>'
            .'<div style="break-inside:avoid">'.str_repeat('Z', 200000).'</div>';
        $flow = Flow::read($html, new Paper());
        $before = memory_get_usage();
        $pages = TextLayout::pages($flow);
        $first = $pages->current();
        $allocated = memory_get_usage() - $before;

        self::assertSame(array_fill(0, 99, 'A'), array_column($first, 'text'));
        self::assertLessThan(4 * 1024 * 1024, $allocated);
    }

    public function testTiedBreaksPreferTheLaterLineUnlessItDisplacesAFixedBlock(): void
    {
        $body = 'Y<p style="break-after:avoid">H</p>I<br>J<br>K<br>A'
            .'<div style="break-inside:avoid;break-before:avoid">B<br>C<p style="break-before:avoid">D</p></div>E<br>F';
        $rules = '@page { size:96px 80px; margin:0 } @page :right { height:60px } @page :first { height:40px }';

        $short = $this->pages($body.'<div style="height:20px">G</div>', pageRules: $rules);
        $tall = $this->pages($body.'<div style="height:80px">G</div>', pageRules: $rules);

        self::assertSame([
            ['Y'], ['H', 'I', 'J', 'K'], ['A', 'B'], ['C', 'D', 'E', 'F'], ['G'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $short));
        self::assertSame([
            ['Y'], ['H', 'I', 'J', 'K'], ['A'], ['B', 'C', 'D', 'E'], ['F'], ['G'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $tall));
    }

    public function testBreakAfterYieldsToAnIndivisibleBlockOnTheThirdSheet(): void
    {
        foreach ([96, 48, 192] as $width) {
            $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C<br>D<div style="height:60px">X</div>',
                '@page :first { width:'.$width.'px }', self::TALL_RIGHT);

            self::assertSame([
                [['A', 0, 14], ['H', 0, 34]],
                [['B', 0, 14], ['C', 0, 34]],
                [['D', 0, 14], ['X', 0, 34]],
            ], $this->lines($pages));
        }
    }

    public function testBreakAfterYieldsToAnIndivisibleBlockManySheetsLater(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>'
            .str_repeat('1<br>2<br>3<br>4<br>5<br>6<br>', 10)
            .'B<br>C<br>D<div style="height:60px">X</div>', pageRules: self::TALL_RIGHT);

        $expected = [[['A', 0, 14], ['H', 0, 34]]];
        for ($i = 0; $i < 10; $i++) {
            $expected[] = [['1', 0, 14], ['2', 0, 34]];
            $expected[] = [['3', 0, 14], ['4', 0, 34], ['5', 0, 54], ['6', 0, 74]];
        }
        $expected[] = [['B', 0, 14], ['C', 0, 34]];
        $expected[] = [['D', 0, 14], ['X', 0, 34]];
        self::assertSame($expected, $this->lines($pages));
    }

    public function testPlanningAFixedBlockHundredsOfSheetsLater(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>'
            .str_repeat('1<br>2<br>3<br>4<br>5<br>6<br>', 150)
            .'B<br>C<br>D<div style="height:60px">X</div>', pageRules: self::TALL_RIGHT);

        self::assertGreaterThanOrEqual(303, count($pages));
        self::assertSame(1, count($pages) % 2);
        self::assertSame('AH'.str_repeat('123456', 150).'BCDX', implode(array_column(array_merge(...$pages), 'text')));
    }

    public function testBreakAfterKeepsTheHeadingWithTheNextLineWhenTheRestCanSplit(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C<br>D', pageRules: self::TALL_RIGHT);

        self::assertSame([
            [['A', 0, 14]],
            [['H', 0, 14], ['B', 0, 34]],
            [['C', 0, 14], ['D', 0, 34]],
        ], $this->lines($pages));
    }

    public function testNestedBreakBeforeKeepsTheGroupOnTwoSheetsWhenTheThirdIsNarrower(): void
    {
        $this->assertNestedBreakBefore('@page :right { width:48px } @page :first { width:96px }');
    }

    public function testNestedBreakBeforeKeepsTheGroupOnTwoSheetsWhenTheThirdCannotHoldALine(): void
    {
        $this->assertNestedBreakBefore('@page :right { height:1px } @page :first { height:60px }');
    }

    private function assertNestedBreakBefore(string $overrides): void
    {
        $pages = $this->pages('A<div style="break-inside:avoid">B<br>C<p style="break-before:avoid">D</p>E</div>',
            pageRules: '@page { size:96px 60px; margin:0 } '.$overrides);

        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]],
            [['C', 0, 14], ['D', 0, 34], ['E', 0, 54]],
        ], $this->lines($pages));
    }

    public function testNestedBordersCloseOnlyOnTheLastFragment(): void
    {
        $pages = $this->pages('<div style="border:2px solid red"><p style="border:1px solid blue">'
            .'A<br>B<br>C<br>D<br>E<br>F</p></div>');

        self::assertSame([
            [['A', 11, 21]],
            [['B', 7, 22], ['C', 7, 42], ['D', 7, 62], ['E', 7, 82]],
            [['F', 11, 18]],
        ], $this->lines($pages));
        self::assertSame([7, 8, 7], array_map('count', $pages));
        self::assertContainsEquals(new Rectangle('ff0000', 8, 4, 96, 2), $pages[0]);
        self::assertContainsEquals(new Rectangle('0000ff', 6, 8, 1, 80), $pages[1]);
        self::assertContainsEquals(new Rectangle('0000ff', 10, 24, 92, 1), $pages[2]);
        self::assertContainsEquals(new Rectangle('ff0000', 8, 25, 96, 2), $pages[2]);
    }

    public function testAvoidedGroupsMoveToTheTallerSheetAndSplitBeforeTheShorterOne(): void
    {
        $pages = $this->pages('A<div style="break-inside:avoid">B<br>C<br>D</div>'
            .'<div style="break-inside:avoid">E<br>F<br>G</div>', '@page :left { height:100px }');

        self::assertSame([
            [['A', 8, 18]],
            [['B', 4, 22], ['C', 4, 42], ['D', 4, 62], ['E', 4, 82], ['F', 4, 102]],
            [['G', 8, 18]],
        ], $this->lines($pages));
    }

    public function testAHeadingStaysOnTheCoverWhenMovingItWouldLeaveItAlone(): void
    {
        $pages = $this->pages('<p style="break-after:avoid">A<br>B</p>'
            .'<div style="break-inside:avoid"><p style="break-inside:avoid">C<br>D<br>E</p></div>',
            '@page :left, :right { size:120px 60px; margin:0 } @page :first { height:40px }');

        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]],
            [['C', 0, 14], ['D', 0, 34], ['E', 0, 54]],
        ], $this->lines($pages));
    }

    public function testTheCoverCanMatchTheSecondSheetEvenWhenTheThirdCannotHoldTheBlock(): void
    {
        foreach (['height:40px', 'height:1px', 'width:48px'] as $rule) {
            $pages = $this->pages('A<br>B<p style="break-after:avoid">C<br>D</p>E<div style="height:60px">F</div>',
                '@page :right { '.$rule.' } @page :first { height:80px; width:96px }');

            self::assertSame([
                [['A', 8, 18], ['B', 8, 38], ['C', 8, 58], ['D', 8, 78]],
                [['E', 4, 22], ['F', 4, 42]],
            ], $this->lines($pages));
        }
    }

    public function testAnAvoidedBreakOnTheThirdSheetCannotDisplaceAnIndivisibleBlock(): void
    {
        $pages = $this->pages(str_repeat('O<br>', 6)
            .'<p style="break-after:avoid">A<br>B</p>C<div style="height:60px">D</div>');

        self::assertSame([
            [['A', 8, 18], ['B', 8, 38]],
            [['C', 4, 22], ['D', 4, 42]],
        ], $this->lines(array_slice($pages, 2)));
    }

    public function testBreakAfterMovesTheHeadingWithAFixedHeightBlockToTheFourthSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<br>F<br>G<p style="break-after:avoid">H</p>'
            .'<div style="height:40px;background:yellow">I</div>J');

        self::assertSame([
            [['G', 8, 18]],
            [['H', 4, 22], ['I', 4, 42], ['J', 4, 82]],
        ], $this->lines(array_slice($pages, 2)));
        self::assertContainsEquals(new Rectangle('ffff00', 4, 28, 96, 40), $pages[3]);
    }

    public function testBreakAfterYieldsWhenTheMinimumHeightExceedsTheNextSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<div style="min-height:56px;break-after:avoid;background:yellow">'
            .'<p style="min-height:52px">D</p></div>E');

        self::assertSame([
            [['A', 8, 18], ['B', 8, 38]],
            [['C', 4, 22], ['D', 4, 42]],
            [['E', 8, 18]],
        ], $this->lines($pages));
        self::assertContainsEquals(new Rectangle('ffff00', 4, 28, 96, 56), $pages[1]);
    }

    public function testAnIndivisibleBlockCannotSkipTheShorterSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<br>B<br>C<br>D<div style="height:41px">E<br>F</div>');
    }

    #[TestWith([''])]
    #[TestWith(['@page :first { width:48px }'])]
    public function testACoverBreakCannotMoveOneLineJustToSkipTheShortSheet(string $cover): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<br>B<div style="height:60px">X</div>', $cover,
            '@page { size:96px 60px; margin:0 } @page :left { height:20px }');
    }

    public function testOneParagraphRewrapsAfterTheCoverAndFollowsAlternatingHeights(): void
    {
        $pages = $this->pages('<p>12345ABCDEFGHIJabcdefghijKLMNOPQRSTklmnopqrst0123456789UVWXYZabcdZ</p>',
            '@page :first { size:60px 32px; margin:6px }');

        self::assertSame([
            [['12345', 6, 20]],
            [['ABCDEFGHIJ', 4, 22], ['abcdefghij', 4, 42], ['KLMNOPQRST', 4, 62], ['klmnopqrst', 4, 82]],
            [['0123456789', 8, 18], ['UVWXYZabcd', 8, 38]],
            [['Z', 4, 22]],
        ], $this->lines($pages));
        self::assertCount(1, array_unique(array_column(array_merge(...$pages), 'paragraph')));
    }
}
