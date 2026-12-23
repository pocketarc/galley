<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Layout\BreakPenalties;

final class BreakPenaltiesTest extends TestCase
{
    public function testTheLatestLowestPenaltyWinsAcrossNonadjacentRuns(): void
    {
        $index = new BreakPenalties(12, [0, 2, 4, 6, 9], [0, 1, 3, 1, 2]);

        self::assertSame(8, $index->preferred(2, 11));
        self::assertSame(3, $index->preferred(2, 5));
        self::assertSame(7, $index->preferred(3, 7));
        self::assertSame(1, $index->preferred(1, 11));
    }

    public function testBreaksClipBothEndsAndSkipForbiddenRuns(): void
    {
        $index = new BreakPenalties(10, [0, 3, 6], [1, PHP_INT_MAX, 2]);

        self::assertSame([7 => 2, 6 => 2, 2 => 1, 1 => 1], iterator_to_array($index->breaks(1, 7)));
        self::assertSame(2, $index->preferred(1, 5));
        self::assertNull($index->preferred(3, 5));
        self::assertSame([], iterator_to_array($index->breaks(3, 5)));
    }

    public function testSectionEndIsTheOnlyChoiceWhenItFits(): void
    {
        $index = new BreakPenalties(5, [0, 3], [0, PHP_INT_MAX]);

        self::assertSame(5, $index->preferred(1, 5));
        self::assertSame([5 => 0], iterator_to_array($index->breaks(1, 5)));
    }

    public function testAnEmptyRangeHasNoBreaks(): void
    {
        $index = new BreakPenalties(5, [0], [0]);

        self::assertNull($index->preferred(3, 2));
        self::assertSame([], iterator_to_array($index->breaks(3, 2)));
    }

    public function testOverlappingQueriesCanStartAndEndInsideDifferentRuns(): void
    {
        $index = new BreakPenalties(21, [0, 10, 11], [0, 1, 2]);

        for ($cut = 1; $cut <= 8; ++$cut) {
            self::assertSame(9, $index->preferred($cut + 1, $cut + 10));
        }
        self::assertSame(10, $index->preferred(10, 19));
        self::assertSame(20, $index->preferred(11, 20));
    }
}
