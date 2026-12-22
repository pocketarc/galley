<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Generator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Layout\BreakPlan;
use PocketArc\Galley\Layout\Row;
use PocketArc\Galley\Layout\RowHeights;
use PocketArc\Galley\Paper;
use RecursiveArrayIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;

final class BreakPlanTest extends TestCase
{
    #[TestWith([[2001], [], [1]])]
    #[TestWith([[20, 1981], [], [1]])]
    #[TestWith([[2001], [20], [0]])]
    #[TestWith([[20, 1981], [20], [0]])]
    #[TestWith([[2001], [2001], []])]
    #[TestWith([[20, 20], [2001, 20], [0], 2000, 2021])]
    #[TestWith([[20, 20], [2001, 20], [1], 2021, 2000])]
    public function testATallGroupLimitsTheSearchForEndingSides(
        array $group,
        array $after,
        array $expected,
        int $height = 2001,
        int $followingHeight = 2000,
    ): void {
        $plan = new BreakPlan($this->rows($group, $after), 20, 1, null);

        self::assertSame($expected, $plan->endingSides($height, $followingHeight, []));
        $fits = (new ReflectionProperty($plan, 'fits'))->getValue($plan);
        $states = new RecursiveIteratorIterator(new RecursiveArrayIterator($fits));
        self::assertLessThanOrEqual(20, iterator_count($states));
    }

    public function testThePrecedingLineCanShareTheTallerSheetAndPushTheFinalLineOntoTheOtherSide(): void
    {
        $plan = new BreakPlan($this->rows([2001], [20]), 20, 1, null);

        self::assertSame([0, 1], $plan->endingSides(2021, 2000, []));
    }

    #[TestWith([2000, 2041, 0])]
    #[TestWith([2041, 2000, 1])]
    public function testThePrecedingGroupFitsExactlyWithTheTallBlock(int $height, int $followingHeight, int $tallSide): void
    {
        $plan = new BreakPlan($this->rows([20, 20], [2001, 20]), 20, 1, null);

        self::assertSame([0, 1], $plan->endingSides($height, $followingHeight, []));
        self::assertSame([$tallSide], $plan->endingSides($height, $followingHeight, [400 => 1]));
        self::assertSame([0, 1], $plan->endingSides($height, $followingHeight, []));
    }

    public function testOneExtraPixelInTheLastGroupRulesOutARightEnding(): void
    {
        $plan = new BreakPlan($this->rows(array_fill(0, 100, 20)), 20, 1, null);

        self::assertSame([0, 1], $plan->endingSides(2001, 2000, []));
        self::assertSame([1], $plan->endingSides(2001, 2000, [401 => 1]));
    }

    #[TestWith([100])]
    #[TestWith([800])]
    public function testOnlyExceptionalRowsNeedIndexedHeightsAcrossALongParagraph(int $linesPerPage): void
    {
        $height = 20 * $linesPerPage;
        $lines = 12 * $linesPerPage;
        $before = [21, ...array_fill(0, $lines, 20)];
        $plan = new BreakPlan($this->rows([$height + 1], [21], $before), 20, 1, null);

        self::assertSame([0], $plan->endingSides($height + 21, $height, []));
        $index = (new ReflectionProperty($plan, 'heights'))->getValue($plan);
        self::assertInstanceOf(RowHeights::class, $index);
        $tallBottom = 21 + $lines * 20 + $height + 1;
        self::assertSame([21, $tallBottom, $tallBottom + 21], (new ReflectionProperty($index, 'bottoms'))->getValue($index));
        $fits = (new ReflectionProperty($plan, 'fits'))->getValue($plan);
        $states = new RecursiveIteratorIterator(new RecursiveArrayIterator($fits));
        self::assertLessThanOrEqual(4 * ($lines + 3), iterator_count($states));
    }

    private function rows(array $group, array $after = [], ?array $before = null): Generator
    {
        $paper = new Paper();
        $top = 0;
        $before ??= array_fill(0, 400, 20);
        foreach (array_merge($before, $group, $after) as $index => $height) {
            $row = new Row($top, $top + $height, $paper, 'N', PageBreak::Auto, []);
            $row->canBreakBefore = $index <= count($before) || $index >= count($before) + count($group);
            yield $row;
            $top += $height;
        }
    }
}
