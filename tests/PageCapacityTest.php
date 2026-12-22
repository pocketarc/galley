<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Layout\PageCapacity;
use PocketArc\Galley\Layout\Row;
use PocketArc\Galley\Paper;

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
}
