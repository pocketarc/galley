<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class NamedSectionTest extends PaginationTestCase
{
    public function testEachNotesSectionStartsOnTheRight(): void
    {
        $section = 'A<p style="break-after:avoid">H</p>B<br>C'
            .'<div style="page:Notes;height:60px">X</div><div style="page:Pad">Z</div>';
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page Notes:right { height:60px }',
            str_repeat($section, 100), array_merge(...array_fill(0, 100, ['AH', 'BC', 'X', 'Z'])));
    }

    public function testANamedSectionEndsOnTheLeftWhenItsLastBlockIsOnePixelTooTallForTheRight(): void
    {
        $page = str_repeat('Z', 100);
        $this->assertPdfPages('@page { size:10px 2000px; margin:0 } @page N:left { height:2001px }',
            'A<div style="page:N">'.str_repeat($page, 4).'<div style="height:2001px">X</div></div>',
            ['A', $page, $page, $page, $page, 'X']);
    }

    #[TestWith(['<div style="height:40px">AB</div>', 'Y', ['XY']])]
    #[TestWith(['AB', '<div style="height:21px">Y</div>', ['X', 'Y']])]
    public function testTheBlocksAroundATallBlockDetermineWhichSideEndsTheSection(
        string $before,
        string $after,
        array $ending,
    ): void {
        $left = str_repeat('Z', 101);
        $right = str_repeat('Z', 100);
        $this->assertPdfPages('@page { size:10px 2000px; margin:0 } @page N:left { height:2021px }',
            'A<div style="page:N">'.str_repeat('Z', 400).$before.'<div style="height:2001px">X</div>'.$after.'</div>',
            ['A', $left, $right, $left, str_repeat('Z', 98).'AB', ...$ending]);
    }

    #[TestWith([10])]
    #[TestWith([900])]
    public function testANamedSectionFitsWrappedLinesBetweenFixedHeightBlocks(int $n): void
    {
        $height = 20 * $n;
        $left = str_repeat('Z', $n + 1);
        $right = str_repeat('Z', $n);

        $this->assertPdfPages('@page { size:10px '.$height.'px; margin:0 } @page N:left { height:'.($height + 21).'px }',
            'A<div style="page:N"><div style="height:21px">A</div>'.str_repeat('Z', 12 * $n)
            .'<div style="height:'.($height + 1).'px">X</div><div style="height:21px">Y</div></div>',
            [
                'A', 'A'.$right,
                $right, $left, $right, $left, $right, $left, $right, $left, $right, $left,
                str_repeat('Z', $n - 5), 'X', 'Y',
            ]);
    }

    #[TestWith(['left', 'A', ['A', '1234567890', 'X']])]
    #[TestWith(['right', 'A<div style="page:Pad">Z</div>', ['A', 'Z', '1234567890', 'X']])]
    public function testWrappedLinesCountTowardTheMinimumHeightAcrossPageNames(
        string $side,
        string $prefix,
        array $expected,
    ): void {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:80px } @page B:'.$side.' { width:48px }',
            $prefix.'<div style="page:B;min-height:80px">1234567890<div style="page:C">X</div></div>', $expected);
    }

    public function testTheMinimumHeightCanChangeWhichSideAnEarlierSectionEndsOn(): void
    {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:80px } @page B:right { width:48px }',
            'A<p style="break-after:avoid">H</p>B<br>C'
            .'<div style="page:B;min-height:80px">1234567890<div style="page:C">X</div></div>',
            ['AH', 'BC', '1234567890', 'X']);
    }

    public function testNestedMinimumHeightsCanEndOnDifferentSheets(): void
    {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:120px }'
            .'@page B:left { width:48px } @page D { height:20px }',
            'A<div style="page:B;min-height:120px">Y<div style="min-height:80px">1234567890'
            .'<div style="page:C">X</div></div><div style="page:D">Z</div></div>',
            ['A', 'Y1234567890', 'X', 'Z']);
    }

    public function testARewrapCanReduceTheMinimumHeightRemainingAfterAForcedBreak(): void
    {
        $this->assertPdfPages('@page { size:48px 80px; margin:0 } @page :first { size:96px 20px }'
            .'@page C:right { height:40px } @page C:left { height:60px }',
            'A<div style="min-height:80px">1234567890<div style="page:C">X</div></div>',
            ['A', '1234567890', 'X']);
    }

    #[TestWith(['@page C:right { height:20px } @page C:left { height:40px }'])]
    #[TestWith(['@page C { height:20px }'])]
    public function testAnAvoidedBlockSplitsOnTheCoverToMeetTheMinimumHeightAcrossSections(string $rules): void
    {
        $this->assertPdfPages('@page { size:96px 120px; margin:0 } @page :first { width:10px }'.$rules,
            '<div style="min-height:120px">A<div style="break-inside:avoid">BCDEFG</div>'
            .'<div style="page:C">X</div></div>', ['ABCDEF', 'G', 'X']);
    }

    public function testCoverTrialsSupportAMinimumHeightThatStartsAfterTheCoverAndSpansSections(): void
    {
        $this->assertPdfPages('@page { size:20px 60px; margin:0 } @page :first { width:10px; height:40px }'
            .'@page N:right { height:20px }',
            'ABCD<div style="min-height:40px">Y<div style="page:N;height:40px">Z</div></div>', ['A', 'BCD', 'Y', 'Z']);
    }

    public function testAnEarlierCoverBreakCanPutANamedSectionOnTheRequiredSide(): void
    {
        $this->assertPdfPages('html { font-size:5px } @page { size:4px 14px; margin:0 }'
            .'@page :first { width:30px } @page N:left { height:42px }',
            'A<div style="break-inside:avoid;break-after:avoid">ZZZZZZZZZZ</div>X<div style="page:N;height:42px">Y</div>',
            ['A', 'ZZ', 'ZZ', 'ZZ', 'ZZ', 'ZZ', 'X', 'Y']);
    }

    #[TestWith(['auto', 'X', 'The block must fit within the available width'])]
    #[TestWith(['avoid', 'X', 'The block must fit within the available width'])]
    #[TestWith(['avoid', '<div style="height:9px">X</div>', 'does not fit in the printable area'])]
    #[TestWith(['avoid', '<div style="height:7px">XX</div>', "The content exceeds the block's fixed height."])]
    public function testTheOpeningSectionMustFitBeforeGalleyReportsANamedSectionError(
        string $inside,
        string $opening,
        string $error,
    ): void {
        $html = '<style>html { font-size:5px } @page { size:4px 7px; margin:0 } @page :right { height:14px }'
            .'@page :first { width:6px; height:21px }</style>'
            .'A<div style="break-inside:'.$inside.';break-after:avoid">ZZZZ</div>'.$opening
            .'<div style="page:N;width:9px">Y</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($error);
        Pdf::html($html);
    }

    #[TestWith([10, 7])]
    #[TestWith([17, 9])]
    #[TestWith([100, 71])]
    public function testGalleyReportsTheBlockWidthErrorBeforeTheErrorInALaterNamedSection(int $width, int $words): void
    {
        $html = '<style>html { font-size:4px } @page { size:8px 15px; margin:0 }'
            .'@page :right { width:'.$width.'px } @page :first { height:20px }</style>'
            .'<div style="min-height:5px"><div style="width:'.$width.'px">'.str_repeat('ab ', $words).'</div>'
            .'<div style="page:A;height:20px">X</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html($html);
    }

    #[TestWith([200])]
    #[TestWith([1600])]
    public function testTheParagraphFillsTheCoverWhenTheNamedSectionMustStartOnTheRight(int $n): void
    {
        $height = 3 * $n;
        $left = $height / 8;
        $right = 2 * $height;
        $text = str_repeat('Z', 3 * $n);

        $this->assertPdfPages('html {font-size:2px} @page {size:12px '.$left.'px;margin:0}'
            .'@page :right {height:'.$right.'px} @page :first {width:4px;height:'.$height.'px} @page N:left {height:3px}',
            '<div style="min-height:'.$height.'px;break-after:avoid">'.$text.'</div>'
            .'<div style="height:'.$left.'px">X</div><div style="page:N;height:6px">Y</div>',
            [$text, 'X', 'Y']);
    }

    public function testAnEarlierCoverBreakCanMoveTheLastLineWithItsRemainingMinimumHeight(): void
    {
        $this->assertPdfPages('@page {size:30px 60px;margin:0} @page :right {height:140px}'
            .'@page :first {width:10px;height:180px} @page N:left {height:20px}',
            '<div style="min-height:180px">ABCDEFGHIJKL</div><div style="height:60px">S</div>'
            .'<div style="page:N;height:40px">X</div>', ['A', 'BCDEFGHIJ', 'KL', 'S', 'X']);
    }

    public function testAMinimumHeightCanSpanSeveralSectionsAndBothSidesOfTheSheet(): void
    {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:160px }'
            .'@page B:left { width:48px } @page D { height:60px }',
            'A<div style="page:B;min-height:160px">1234567890<div style="page:C">X<br>Y<br>Z</div>'
            .'<div style="page:D">D</div></div>', ['A', '1234567890', 'XY', 'Z', 'D']);
    }

    public function testTheFinalFragmentMustStillSatisfyTheMinimumHeight(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<div style="page:B;min-height:80px">1234567890<div style="page:C">X</div></div>',
            pageRules: '@page { size:96px 40px; margin:0 } @page B { height:80px } @page B:right { width:48px }');
    }

    public function testARewrapCanLeaveOneLineAloneToStartTheNamedSectionOnTheRight(): void
    {
        $pages = $this->pages('A<br>H<br>B<br>C<br>D<div style="page:Notes;height:60px">X</div>',
            '@page Notes:right { height:60px }', '@page { size:96px 40px; margin:0 } @page :first { width:48px }');

        self::assertSame([
            ['A'], ['H'], ['B', 'C'], ['D'], ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    #[TestWith(['<p style="break-after:avoid">C</p>D'])]
    #[TestWith(['C<p style="break-before:avoid">D</p>'])]
    #[TestWith(['<div style="break-inside:avoid">C<br>D</div>'])]
    public function testACoverRewrapCanBreakAfterTheHeadingToStartTheNamedSectionOnTheLeft(string $heading): void
    {
        $this->assertPdfPages('@page { size:40px 60px; margin:0 } @page :first { width:30px; height:100px }'
            .'@page N:right { height:20px }',
            'A<div>BBBBBBBBBB</div>'.$heading.'<div style="page:N;height:60px">X</div>',
            ['ABBB', 'BBBBBBBC', 'D', 'X']);
    }

    public function testACoverBreakCanSaveTwoSheetsWhenTheAvoidedBlockMustSplit(): void
    {
        $this->assertPdfPages('@page { size:40px 40px; margin:0 } @page :first { size:30px 60px }'
            .'@page N:left { height:60px }',
            'A<div style="break-inside:avoid">BBBBBBBBBBBBB</div>C<br>D<div style="page:N;height:60px">X</div>',
            ['ABBBBBB', 'BBBBBBB', 'CD', 'X']);
    }

    #[TestWith([100, 159, 2, 37, 12])]
    #[TestWith([800, 1278, 3, 293, 106])]
    public function testParagraphMinimumHeightsApplyAfterASpanningBlockEnds(
        int $n,
        int $coverLetters,
        int $thirdPageLetters,
        int $pairsAfterY,
        int $lastPagePairs,
    ): void {
        $height = 3 * $n;
        $rules = 'html { font-size:2px } @page { size:12px '.intdiv($height, 5).'px; margin:0 }'
            .'@page :first { width:4px; height:'.$height.'px } @page N:left { height:'.$height.'px }'
            .'@page N:right { height:4px } p { page:N; min-height:4px }';
        $body = '<div style="min-height:'.$height.'px">'.str_repeat('Z', intdiv(18 * $n, 5) + 1)
            .'<div style="page:N;height:6px">Y</div></div>'.str_repeat('<p>A<br>B</p>', 2 * $n);
        $left = 'B'.str_repeat('AB', intdiv($n, 2) - 1);

        $this->assertPdfPages($rules, $body, [
            str_repeat('Z', $coverLetters), str_repeat('Z', 2 * $n), str_repeat('Z', $thirdPageLetters),
            'Y'.str_repeat('AB', $pairsAfterY),
            'A', $left, 'A', $left, 'A', $left, 'A', 'B'.str_repeat('AB', $lastPagePairs),
        ]);
    }

    public function testAForcedSectionCanLeaveAMinimumHeightForTheLastNamedPage(): void
    {
        $rules = 'html { font-size:2px } @page { size:12px 960px; margin:0 }'
            .'@page :first { size:4px 4800px } @page N:left { height:4800px } @page N:right { height:4px }';
        $body = '<div style="min-height:4800px">'.str_repeat('Z', 5761)
            .str_repeat('<div style="break-before:page">Y</div>', 320)
            .'<div style="page:N;height:6px">X</div></div>';

        $this->assertPdfPages($rules, $body, [
            str_repeat('Z', 2559), str_repeat('Z', 3200), 'ZZ', ...array_fill(0, 320, 'Y'), 'X',
        ]);
    }

    #[TestWith(['break-before:page', self::TALL_RIGHT])]
    #[TestWith(['page:Notes', self::TALL_RIGHT])]
    #[TestWith(['page:Notes', '@page { size:96px 40px; margin:0 }'])]
    public function testBreakAfterYieldsToAFixedBlockAcrossAForcedBreak(string $break, string $rules): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C<div style="'.$break.';height:60px">X</div>',
            '@page Notes:right { height:80px } @page Notes:left { height:40px }', $rules);

        self::assertSame([
            ['A', 'H'], ['B', 'C'], ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testTheNamedSectionUsesItsOwnWidthAndMarginsOnEachSide(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C'
            .'<div style="page:Notes;height:60px">123456</div>'
            .'<div style="page:Notes;break-before:page">123456</div>',
            '@page Notes:right { size:60px 88px; margin:4px 6px }'
            .'@page Notes:left { size:112px 56px; margin:8px }', self::TALL_RIGHT);

        self::assertSame([
            [['A', 0, 14], ['H', 0, 34]],
            [['B', 0, 14], ['C', 0, 34]],
            [['12345', 6, 18], ['6', 6, 38]],
            [['123456', 8, 22]],
        ], $this->lines($pages));
    }

    public function testTheNextSectionUsesItsOwnBreaksAfterAFixedBlockAndANamedCover(): void
    {
        $body = 'A<p style="break-after:avoid">H</p>B<br>C<br>D<div style="height:60px">X</div>';
        $pages = $this->pages($body.'<div style="page:Cover">123456</div>'
            .'<div style="page:Notes">A<p style="break-after:avoid">H</p>B<br>C<br>D<br>E<br>F<br>G<br>I'
            .'<div style="height:60px">X</div></div>',
            '@page Cover { size:48px 40px } @page Notes:right { height:40px } @page Notes:left { height:80px }',
            self::TALL_RIGHT);

        self::assertSame([
            ['A', 'H'], ['B', 'C'], ['D', 'X'], ['12345', '6'],
            ['A', 'H'], ['B', 'C', 'D', 'E'], ['F', 'G'], ['I', 'X'],
        ],
            array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testAFollowingNameChangeEndsTheSearchForAnAvoidedBreak(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">B</p>C<div style="page:Notes">123456</div>',
            '@page Notes:right { size:48px 40px; margin:0 } @page Notes:left { size:1px }');

        self::assertSame([
            [['A', 8, 18]],
            [['B', 4, 22], ['C', 4, 42]],
            [['12345', 0, 14], ['6', 0, 34]],
        ], $this->lines($pages));
    }

    public function testAHeadingInANamedSectionDoesNotEndUpAloneOnTheNextSheet(): void
    {
        $pages = $this->pages('First<p style="break-before:page">Second</p>'
            .'<div style="page:Notes"><p style="break-after:avoid">A<br>B<br>C</p>'
            .'<div style="break-inside:avoid"><p style="break-inside:avoid">D<br>E</p></div></div>',
            '@page Notes:right { height:60px } @page Notes:left { height:40px }');

        self::assertSame([
            [['A', 8, 18], ['B', 8, 38], ['C', 8, 58]],
            [['D', 4, 22], ['E', 4, 42]],
        ], $this->lines(array_slice($pages, 2)));
    }
}
