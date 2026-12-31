<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Layout\HeightLimits;
use PocketArc\Galley\Layout\Row;
use PocketArc\Galley\Paper;
use WeakReference;

final class HeightLimitsTest extends TestCase
{
    #[TestWith([59, 80])]
    #[TestWith([60, 79])]
    public function testNestedLimitsAfterAChangeInPageWidth(int $inner, int $outer): void
    {
        $check = static function (int $inner, int $outer): void {
            $limits = new HeightLimits();
            $first = new Row(0, 20, new Paper(100, 60, 0), '', PageBreak::Auto, []);
            $limits->open($first, $inner);
            $limits->open($first, $outer);
            $limits->check([$first]);
            $limits->check([]);

            $last = new Row(90, 110, new Paper(120, 80, 0), '', PageBreak::Auto, []);
            $last->closeMinimum(1, 10, 0);
            $limits->close($last, 110);
            $last->closeMinimum(2, 0, 0);
            $limits->close($last, 110);
            self::assertSame(0, $last->extend([], 0));
            self::assertSame(40, $last->extend([1 => 30, 2 => 40], 0));
            $limits->check([$last]);
        };
        $check(60, 80);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        $check($inner, $outer);
    }

    public function testRowsDiscardedDuringATrialDoNotAffectTheFinalHeight(): void
    {
        $limits = new HeightLimits();
        $first = new Row(0, 20, new Paper(100, 60, 0), '', PageBreak::Auto, []);
        $limits->open($first, 40);
        $limits->check([$first]);

        $trial = new Row(20, 60, new Paper(100, 60, 0), '', PageBreak::Auto, []);
        $limits->close($trial, 60);
        $reference = WeakReference::create($trial);
        unset($trial);
        self::assertNull($reference->get());

        $final = new Row(20, 40, new Paper(200, 60, 0), '', PageBreak::Auto, []);
        $limits->close($final, 40);
        $limits->check([$final]);
    }
}
