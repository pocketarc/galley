<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Layout\SectionFailure;
use PocketArc\Galley\Layout\SectionPlan;
use PocketArc\Galley\Layout\SectionSpan;
use ReflectionFunction;

final class SectionPlanTest extends TestCase
{
    private const int SECTIONS = 100;

    public function testTrialsReuseForcedSectionsBeforeTheMinimumHeightIsMet(): void
    {
        $sections = static function (int $side): Generator {
            yield [];
            for ($i = 0; $i < 320; ++$i) {
                yield new SectionSpan($side === 0 ? 2 : 4, [$side]);
            }
            yield static fn (array $remaining) => $remaining[0] <= ($side === 0 ? 10 : 20)
                ? [[$side], []]
                : [[], []];
        };
        $trial = SectionPlan::trials($sections(0), $sections(1));

        foreach (range(1000, 960) as $minimum) {
            $expected = match (true) {
                $minimum > 980 => [SectionFailure::Block, null],
                $minimum > 970 => [null, 0],
                default => [null, null],
            };
            self::assertSame($expected, $trial([$minimum]));
        }
        self::assertCount(2, (new ReflectionFunction($trial))->getStaticVariables()['measures']);
    }

    public function testBothEndingSidesCanShareOnlyTheSameHeightAdjustment(): void
    {
        $either = new SectionSpan(20, [0, 1]);
        $right = new SectionSpan(30, [0]);
        $left = new SectionSpan(30, [1]);

        self::assertNull($either->followedBy($right, $either));
        self::assertSame([[0, 1], [0, 10]], $either->followedBy($right, $left)([12, 60]));
        self::assertSame([[0], [10]], $either->followedBy($right, $right)([60]));
        self::assertSame([[1], [0]], $right->followedBy($either, $left)([60]));
    }

    #[DataProvider('endings')]
    public function testCoverTrialsReuseSectionsAfterTheMinimumHeightIsMet(
        array $lastSection,
        ?SectionFailure $failure,
        ?int $endSide,
    ): void {
        $measured = 0;
        $trial = SectionPlan::trials(
            $this->sections(0, $lastSection[0], $measured),
            $this->sections(1, $lastSection[1], $measured),
        );

        foreach (range(50, 1) as $minimum) {
            self::assertSame([$failure, $endSide], $trial([$minimum]));
        }
        self::assertGreaterThanOrEqual(self::SECTIONS, $measured);
        self::assertLessThanOrEqual(2 * (self::SECTIONS + 50), $measured);
    }

    public static function endings(): array
    {
        $right = [[0], []];
        $left = [[1], []];

        return [
            'either side' => [[$right, $left], null, null],
            'right only' => [[$right, [[], []]], null, 0],
            'left only' => [[[[], []], $left], null, 1],
            'neither side' => [[[[], []], [[], []]], SectionFailure::Block, null],
            'over the page limit' => [[SectionFailure::PageLimit, [[], []]], SectionFailure::PageLimit, null],
        ];
    }

    private function sections(int $side, array|SectionFailure $lastSection, int &$measured): Generator
    {
        yield [];
        for ($section = 1; $section <= self::SECTIONS; ++$section) {
            yield static function (array $remaining) use ($side, $section, $lastSection, &$measured): array|SectionFailure {
                ++$measured;
                if ($section === self::SECTIONS) {
                    return $lastSection;
                }

                return [[$side], array_map(static fn (int $height) => max(0, $height - 50), $remaining)];
            };
        }
    }
}
