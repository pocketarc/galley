<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Generator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Layout\BreakPlan;
use PocketArc\Galley\Layout\Row;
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
    public function testATallGroupLimitsTheSearchForEndingSides(array $group, array $after, array $expected): void
    {
        $plan = new BreakPlan($this->rows($group, $after), 20, 1, null);

        self::assertSame($expected, $plan->endingSides(2001, 2000, []));
        $fits = (new ReflectionProperty($plan, 'fits'))->getValue($plan);
        $states = new RecursiveIteratorIterator(new RecursiveArrayIterator($fits));
        self::assertLessThanOrEqual(20, iterator_count($states));
    }

    public function testThePrecedingLineCanShareTheTallerSheetAndPushTheFinalLineOntoTheOtherSide(): void
    {
        $plan = new BreakPlan($this->rows([2001], [20]), 20, 1, null);

        self::assertSame([0, 1], $plan->endingSides(2021, 2000, []));
    }

    public function testOneExtraPixelInTheLastGroupRulesOutARightEnding(): void
    {
        $plan = new BreakPlan($this->rows(array_fill(0, 100, 20)), 20, 1, null);

        self::assertSame([0, 1], $plan->endingSides(2001, 2000, []));
        self::assertSame([1], $plan->endingSides(2001, 2000, [401 => 1]));
    }

    private function rows(array $group, array $after = []): Generator
    {
        $paper = new Paper();
        $top = 0;
        foreach (array_merge(array_fill(0, 400, 20), $group, $after) as $index => $height) {
            $row = new Row($top, $top + $height, $paper, 'N', PageBreak::Auto, []);
            $row->canBreakBefore = $index <= 400 || $index >= 400 + count($group);
            yield $row;
            $top += $height;
        }
    }
}
