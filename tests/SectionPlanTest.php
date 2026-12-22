<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Layout\SectionFailure;
use PocketArc\Galley\Layout\SectionPlan;

final class SectionPlanTest extends TestCase
{
    private const int SECTIONS = 100;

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
