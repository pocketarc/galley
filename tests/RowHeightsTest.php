<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Layout\RowHeights;

final class RowHeightsTest extends TestCase
{
    #[TestWith([256])]
    #[TestWith([4096])]
    public function testCoverTrialsShareTheHeightsAndMinimumsAfterTheFirstBlock(int $pairs): void
    {
        $heights = [0 => 6];
        $minimums = [];
        for ($row = 1; $row < 2 * $pairs; $row += 2) {
            $minimums[$row] = 4;
            $heights[$row + 1] = 4;
        }
        $base = new RowHeights(2 * $pairs + 1, 3, $heights, $minimums);
        $last = 2 * $pairs - 1;
        $trials = [];
        $before = memory_get_usage();
        for ($space = 1; $space <= 64; ++$space) {
            $trial = $base->withExtra([0 => $space]);
            $trials[] = $trial;
            $bottom = 6 + $space + 7 * ($pairs - 1);
            self::assertSame([$last, $last], $trial->breakRange(0, $bottom + 3, 4));
            self::assertSame([$last + 1, $last + 1], $trial->breakRange(0, $bottom + 4, 4));
        }
        self::assertLessThan(1024 * 1024, memory_get_usage() - $before);
        self::assertSame([$last, $last], $trials[0]->breakRange(0, 7 * $pairs + 3, 4));
    }

    public function testGrowingAndShrinkingRowsMatchesMeasuringTheAdjustedRowsDirectly(): void
    {
        $minimums = [0 => 47, 2 => 43, 3 => 30, 4 => 80, 5 => 17, 7 => 41];
        $base = new RowHeights(8, 20, [0 => 10, 3 => 12, 5 => 15], $minimums);
        $trial = $base->withExtra([6 => -10, 1 => 5, 3 => -3, 5 => 10, 0 => 8]);
        $expected = new RowHeights(8, 20, [0 => 18, 1 => 25, 3 => 9, 5 => 25, 6 => 10], $minimums);

        for ($start = 0; $start < 8; ++$start) {
            foreach ([9, 17, 25, 41, 47, 68, 79, 80, 81, 120] as $height) {
                self::assertSame($expected->breakRange($start, $height, 50), $trial->breakRange($start, $height, 50));
            }
        }
    }

    public function testTheFirstFittingStartAccountsForAMinimumBeyondTheLastLine(): void
    {
        $base = new RowHeights(6, 20, [3 => 10], [2 => 100]);
        $trial = $base->withExtra([1 => -10, 4 => 10]);

        self::assertSame(2, $base->firstFittingStart(110));
        self::assertSame(1, $trial->firstFittingStart(110));
        self::assertSame(2, $trial->firstFittingStart(100));
        self::assertSame(3, $trial->firstFittingStart(99));
        self::assertSame(4, $trial->firstFittingStart(50));
        self::assertSame(6, $trial->firstFittingStart(19));
        self::assertSame(0, $trial->firstFittingStart(130));
    }

    public function testOverlappingMinimumHeightsApplyOnlyFromTheStartOfThePage(): void
    {
        $heights = new RowHeights(7, 20, [0 => 10, 3 => 12], [1 => 75, 2 => 32, 4 => 50]);

        self::assertSame([1, 1], $heights->breakRange(0, 80, 75));
        self::assertSame([2, 1], $heights->breakRange(0, 80, 74));
        self::assertSame([3, 4], $heights->breakRange(0, 85, 70));
        self::assertSame([3, 4], $heights->breakRange(1, 80, 70));
        self::assertSame([3, 4], $heights->breakRange(2, 80, 70));
        self::assertSame([7, 7], $heights->breakRange(3, 80, 70));
    }

    public function testExtraSpaceChangesBothRowPositionsAndMinimumHeightLimitsForOneTrial(): void
    {
        $heights = new RowHeights(6, 20, [3 => 10], [2 => 40]);
        self::assertSame([2, 4], $heights->breakRange(0, 80, 60));

        $trial = $heights->withExtra([4 => 10, 1 => 5]);

        self::assertSame([2, 2], $trial->breakRange(0, 80, 60));
        self::assertSame([2, 4], $trial->breakRange(0, 85, 60));
        self::assertSame([5, 5], $trial->breakRange(0, 105, 20));
        self::assertSame([2, 4], $heights->breakRange(0, 80, 60));
    }
}
