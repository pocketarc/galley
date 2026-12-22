<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;

final class VariablePageHeightTest extends TestCase
{
    private const string PAGES = '@page :right { size:112px 48px; margin:4px 8px }'
        .'@page :left { size:104px 96px; margin:8px 4px }';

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

    public function testAnAvoidedBreakOnTheThirdSheetCannotDisplaceAnIndivisibleBlock(): void
    {
        $pages = $this->pages(str_repeat('O<br>', 6)
            .'<p style="break-after:avoid">A<br>B</p>C<div style="height:60px">D</div>');

        self::assertSame([
            [['A', 8, 18], ['B', 8, 38]],
            [['C', 4, 22], ['D', 4, 42]],
        ], $this->lines(array_slice($pages, 2)));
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

    private function pages(string $body, string $css = ''): array
    {
        $html = '<style>'.self::PAGES.$css.'</style>'.$body;

        return iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
    }

    private function lines(array $pages): array
    {
        $lines = [];
        foreach ($pages as $index => $items) {
            $lines[$index] = [];
            foreach ($items as $item) {
                if ($item instanceof TextLine) {
                    $lines[$index][] = [$item->text, $item->leftPx, $item->baselinePx];
                }
            }
        }

        return $lines;
    }
}
