<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Generator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Layout\BreakPenalties;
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

    public function testTrialsShareThePagesAfterTheAdjustedRow(): void
    {
        $rows = $this->rows([], [], [6, ...array_fill(0, 800, 80)]);
        $plan = new BreakPlan($rows, 3, 1, null);

        self::assertSame([1], $plan->endingSides(80, 80, [0 => 1]));
        $cache = new ReflectionProperty($plan, 'fits');
        $fits = $cache->getValue($plan);
        self::assertTrue($fits[1][1][0][1]);
        self::assertFalse($fits[0][1][0][1]);
        self::assertArrayNotHasKey(0, $fits[1][1][1]);
        self::assertSame([], $plan->endingSides(80, 80, [0 => 75]));
        self::assertSame([1], $plan->endingSides(80, 80, [0 => 74]));
        self::assertSame($fits, $cache->getValue($plan));
    }

    #[TestWith([[], 9])]
    #[TestWith([[2 => 1], 10])]
    public function testARequiredFirstBreakIsLocalToOneCoverTrial(array $extra, int $height): void
    {
        $plan = new BreakPlan($this->rows([], [], array_fill(0, 6, 3)), 3, 1, null);

        self::assertFalse($plan->canStartAt(0, $height, $height, $extra, 1, 3));
        self::assertTrue($plan->canStartAt(0, $height, $height, $extra, 1));
        self::assertFalse($plan->canStartAt(0, $height, $height, $extra, 1, 3));
        self::assertTrue($plan->canStartAt(0, $height, $height, $extra, 1, 2));
        self::assertTrue($plan->canStartAt(0, $height, $height, $extra, 0, 3));
    }

    public function testOnlyACutInsideTheLineCanLeaveTheFirstRowsMinimumOnTheCover(): void
    {
        $rows = $this->rows([], [], [3, 3, 3]);
        $rows->current()->minimumBottom = 12;
        $plan = new BreakPlan($rows, 3, 1, null);

        self::assertFalse($plan->canStartAt(0, 9, 9, [], 1));
        self::assertTrue($plan->canStartAt(0, 9, 9, [], 1, insideLine: true));
        self::assertFalse($plan->canStartAt(0, 9, 9, [2 => 1], 1, insideLine: true));
        self::assertTrue($plan->canStartAt(0, 9, 9, [2 => 1], 0, insideLine: true));
        self::assertFalse($plan->canStartAt(0, 9, 9, [], 1));
    }

    public function testAReusedShortcutCannotSkipAnAdjustedRowThatNowStartsANewPage(): void
    {
        $plan = new BreakPlan($this->rows([], [], array_fill(0, 6, 3)), 3, 0, null);

        self::assertTrue($plan->canStartAt(0, 13, 9, [], 0));
        self::assertTrue($plan->canStartAt(0, 13, 9, [0 => 1], 0));
        self::assertFalse($plan->canStartAt(0, 13, 9, [2 => 1], 0));
        self::assertTrue($plan->canStartAt(0, 13, 9, [3 => 1], 0));
    }

    #[TestWith([2048, [15], 0])]
    #[TestWith([6400, [15], 0])]
    #[TestWith([6400, [13, 2], 0])]
    #[TestWith([6400, [2, 13], 1])]
    public function testAnOversizedAdjustmentDoesNotBuildASearchStackForEarlierLines(
        int $lines,
        array $group,
        int $adjusted,
    ): void {
        $rows = $this->rows($group, [3], array_fill(0, $lines, 3));
        $plan = new BreakPlan($rows, 3, 1, null);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $fits = $plan->canStartAt(0, 4, 4, [$lines + $adjusted => -10], null);
        $allocated = memory_get_peak_usage() - $before;

        self::assertFalse($fits);
        self::assertLessThan(64 * 1024, $allocated);
    }

    #[TestWith([2048, 0, false])]
    #[TestWith([4096, 0, false])]
    #[TestWith([4096, 1, true])]
    public function testOnlyTheEarliestBreakCanLeaveEnoughTextToEndOnTheShorterSide(
        int $lines,
        int $shortfall,
        bool $expected,
    ): void {
        $short = intdiv(3 * $lines, 2);
        $tall = 3 * ($lines - 1) + 6 + $short - $shortfall;
        $rows = $this->rows([12], [$short], array_fill(0, $lines, 3));
        $plan = new BreakPlan($rows, 3, 1, null);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $fits = $plan->canStartAt(0, $short, $tall, [$lines => -6], 1);
        $allocated = memory_get_peak_usage() - $before;

        self::assertSame($expected, $fits);
        self::assertLessThan(64 * 1024, $allocated);
        self::assertTrue($plan->canStartAt(0, $short, $tall, [$lines => -6], 0));
    }

    public function testAdjustmentsInTheSameGroupCanFitExactlyOnTheTallerSheet(): void
    {
        $plan = new BreakPlan($this->rows([2, 13], [3], [3]), 3, 0, null);

        self::assertFalse($plan->canStartAt(0, 4, 6, [1 => 2, 2 => -10], 0));
        self::assertTrue($plan->canStartAt(0, 4, 6, [1 => 1, 2 => -10], 0));
        self::assertTrue($plan->canStartAt(1, 4, 6, [0 => 10, 2 => -12], 1));
    }

    public function testAnAdjustmentInTheMiddleOfASectionCanRuleOutBothEndingSides(): void
    {
        $lines = 6400;
        $plan = new BreakPlan($this->rows([2, 2], [3], array_fill(0, $lines, 3)), 3, 1, null);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $sides = $plan->endingSides(4, 4, [$lines + 1 => 1]);
        $allocated = memory_get_peak_usage() - $before;

        self::assertSame([], $sides);
        self::assertLessThan(64 * 1024, $allocated);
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

    #[TestWith([800])]
    #[TestWith([3200])]
    public function testTheProgressCheckReusesThreePenaltyRunsAcrossAllCuts(int $n): void
    {
        $plan = new BreakPlan($this->nestedAvoidance($n), 3, 0, null);
        $cuts = [...range($n - 1, 1), $n];

        self::assertSame($n, $plan->choose($cuts, $n, 3 * $n + 1, 3 * $n));
        $index = (new ReflectionProperty($plan, 'penalties'))->getValue($plan);
        self::assertInstanceOf(BreakPenalties::class, $index);
        $tree = (new ReflectionProperty($index, 'tree'))->getValue($index);
        self::assertNotEmpty($tree);
        self::assertLessThanOrEqual(6, count($tree));
    }

    #[TestWith([200])]
    #[TestWith([1600])]
    public function testPreferredSearchSkipsFailedCutsBeforeTwoConsecutiveTallBlocks(int $n): void
    {
        $height = 3 * $n;
        $block = $height + 1;
        $rows = [$block, ...array_fill(0, 4 * $n, 3), $block, $block];
        $plan = new BreakPlan($this->avoidedRows($rows), 3, 0, null);

        self::assertNull($plan->choose(range($n, 1), $n, $height, 2 * $height));
        $previousCuts = (new ReflectionProperty($plan, 'previousCuts'))->getValue($plan);
        $longest = 0;
        foreach ($previousCuts[2][0] as $links) {
            foreach ($links as $failedRow => $previous) {
                $longest = max($longest, $failedRow - $previous);
            }
        }
        self::assertGreaterThanOrEqual(intdiv($n, 2), $longest);
    }

    public function testPreferredSearchStopsAtAFailedZeroPenaltyCutEvenWhenAnEarlierCutFits(): void
    {
        $plan = new BreakPlan($this->avoidedRows(array_fill(0, 7, 3), zeroPenaltyAt: 3), 3, 0, 1);

        self::assertSame(1, $plan->choose([1], 1, 9, 12));
        $fits = (new ReflectionProperty($plan, 'fits'))->getValue($plan);
        self::assertFalse($fits[1][0][0][4]);
        self::assertFalse($fits[1][0][0][3]);
        self::assertArrayNotHasKey(2, $fits[1][0][0]);
        self::assertFalse($fits[1][0][1][1]);
        self::assertTrue($fits[1][1][0][2]);
    }

    private function avoidedRows(array $heights, ?int $zeroPenaltyAt = null): Generator
    {
        foreach ($this->rows([], [], $heights) as $index => $row) {
            $row->avoidInsideDepth = $index === $zeroPenaltyAt ? 0 : 1;
            yield $row;
        }
    }

    private function nestedAvoidance(int $n): Generator
    {
        $paper = new Paper();
        for ($i = 0; $i <= 2 * $n; ++$i) {
            $row = new Row(3 * $i, 3 * $i + 3, $paper, '', $i === $n ? PageBreak::Avoid : PageBreak::Auto, []);
            $row->avoidInsideDepth = $i > $n ? 2 : 0;
            yield $row;
        }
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
