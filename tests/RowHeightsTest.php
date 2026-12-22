<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Layout\RowHeights;

final class RowHeightsTest extends TestCase
{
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
