<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\Text;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\PageCapacity;
use PocketArc\Galley\Layout\Row;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use ReflectionProperty;

final class PageCapacityTest extends TestCase
{
    #[TestWith([0, 20])]
    #[TestWith([20, 0])]
    public function testAnUnavailableSheetCannotExhaustThePageBudget(int $next, int $following): void
    {
        $capacity = new PageCapacity(2, 20, $next, $following);
        $paper = new Paper(10, 20, 0);
        foreach ([0, 20, 40, 60] as $top) {
            self::assertTrue($capacity->accepts(new Row($top, $top + 20, $paper, '', PageBreak::Auto, [])));
            self::assertSame($top >= 20 + $next, $capacity->unavailable);
        }
    }

    public function testAnAvailableSheetStillCountsAgainstThePageBudget(): void
    {
        $capacity = new PageCapacity(1, 20, 20, 0);
        $paper = new Paper(10, 20, 0);
        self::assertTrue($capacity->accepts(new Row(0, 20, $paper, '', PageBreak::Auto, [])));
        self::assertFalse($capacity->accepts(new Row(20, 40, $paper, '', PageBreak::Auto, [])));
        self::assertFalse($capacity->unavailable);
    }

    #[TestWith(['width:20px', 'The printable width cannot change at an automatic page break after the second sheet.'])]
    #[TestWith(['height:1px', 'The sheet width and height, including margins, must each be between 4 and 19,200 pixels.'])]
    #[TestWith(['height:10px', 'The page must be at least one character wide and one line high.'])]
    public function testLookaheadStopsAtTheFirstRowOnAnUnavailableSheet(string $rule, string $message): void
    {
        $pages = TextLayout::pages($this->measuredFlow('@page :right { '.$rule.' } @page :first { width:10px; height:40px }'));
        self::assertSame(['A', 'B'], array_column($pages->current(), 'text'));
        self::assertSame(['A', 'B', 'C', 'D', 'E'], array_keys(MeasuredRowText::$rows));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $pages->next();
    }

    public function testCoverTrialsStopMeasuringAtTheUnavailableThirdSheet(): void
    {
        $flow = $this->measuredFlow('@page :right { width:20px }');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The printable width cannot change at an automatic page break after the second sheet.');
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame(['A', 'B', 'C', 'D', 'E'], array_keys(MeasuredRowText::$rows));
        }
    }

    public function testRewrappingOnAWiderSecondSheetCanAvoidAnUnavailableThirdSheet(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :right { width:10px }</style>ABCDEF';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([['A', 'B'], ['CD', 'EF']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    private function measuredFlow(string $rules): Flow
    {
        $html = '<style>@page { size:10px 40px; margin:0 }'.$rules.'</style>'.implode('<br>', range('A', 'Z'));
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, MeasuredRowText::class);
        MeasuredRowText::$rows = [];

        return $flow;
    }
}

final class MeasuredRowText extends Text
{
    public static array $rows = [];

    public function __destruct()
    {
        self::$rows[$this->data] = true;
    }
}
