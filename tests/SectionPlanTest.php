<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Layout\SectionFailure;
use PocketArc\Galley\Layout\SectionPlan;
use PocketArc\Galley\Layout\SectionSpan;
use PocketArc\Galley\Pdf;
use ReflectionFunction;

final class SectionPlanTest extends TestCase
{
    private const int SECTIONS = 100;
    private const string WIDTH_ERROR = 'The block must fit within the available width and be wide enough for at least one character.';
    private const string WIDTH_CHANGE = 'The printable width cannot change at an automatic page break after the second sheet.';
    private const string NARROW_COVER = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
        .'@page N { size:10px 20px } @page N:right { width:30px }</style>';

    #[TestWith(['A', 'right', 'break-inside:avoid', self::WIDTH_CHANGE])]
    #[TestWith(['AB', 'left', 'break-inside:avoid', self::WIDTH_CHANGE])]
    #[TestWith(['A', 'right', 'width:30px', self::WIDTH_ERROR])]
    #[TestWith(['A', 'right', 'height:20px', "The content exceeds the block's fixed height."])]
    #[TestWith(['A<div style="page:Q">Q</div>', 'left', 'width:30px', self::WIDTH_ERROR])]
    public function testAForcedBreakReportsTheErrorOnTheRequiredSide(
        string $opening,
        string $wider,
        string $style,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>@page { size:10px 20px; margin:0 } @page N:'.$wider.' { width:30px }</style>'
            .$opening.'<div style="page:N;'.$style.'">XYZ</div>');
    }

    #[TestWith(['break-inside:avoid', self::WIDTH_CHANGE])]
    #[TestWith(['width:30px', self::WIDTH_ERROR])]
    #[TestWith(['height:20px', "The content exceeds the block's fixed height."])]
    public function testEveryCoverBreakForcesTheNamedSectionOntoTheNarrowSide(string $style, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html(self::NARROW_COVER.'ABCDEFG<div style="page:N;'.$style.'">XYZ</div>');
    }

    #[TestWith(['ABCDEF', [10, 20, 30]])]
    #[TestWith(['ABCDEFGH', [10, 20, 20, 20, 30]])]
    public function testAnAlternativeCoverBreakCanReachTheWiderSide(string $opening, array $widths): void
    {
        $pdf = Pdf::html(self::NARROW_COVER.$opening.'<div style="page:N;width:30px">XYZ</div>');

        self::assertSame($widths, array_column($pdf->papers, 'widthPx'));
    }

    public function testAnEarlierCoverBreakCanFitTheOpeningButLeaveTheNamedSectionOnTheWrongSide(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :right { height:100px }'
            .'@page :first { size:30px 60px } @page N { size:10px 20px } @page N:right { width:30px }</style>'
            .str_repeat('A', 26).'<div style="height:80px">X</div>';
        self::assertCount(5, Pdf::html($html)->papers);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::WIDTH_ERROR);
        Pdf::html($html.'<div style="page:N;width:30px">XYZ</div>');
    }

    #[TestWith(['AB'])]
    #[TestWith(['ABCDEFG'])]
    public function testTheLastOpeningRowIsValidatedBeforeTheNamedSection(string $opening): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::WIDTH_ERROR);
        Pdf::html(self::NARROW_COVER.$opening.'<div style="width:60px">X</div><div style="page:N;height:20px">XYZ</div>');
    }

    public function testAnOversizedOpeningBlockPrecedesTheNamedSectionError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html(self::NARROW_COVER.'ABCDEFG<div style="height:60px">X</div><div style="page:N;width:30px">XYZ</div>');
    }

    public function testAnOpeningBlockCannotSkipTheShortSideToReachTheNamedSection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html('<style>@page { size:30px 20px; margin:0 } @page :right { height:80px }'
            .'@page :first { size:10px 120px } @page N { size:10px 20px } @page N:right { width:30px }</style>'
            .'<div style="break-inside:avoid">'.str_repeat('A', 32).'</div>'
            .'<div style="height:40px">X</div><div style="page:N;width:30px">XYZ</div>');
    }

    #[TestWith(['ABCDEFG', 'left', 0, "The content exceeds the block's fixed height."])]
    #[TestWith(['ABCDEFG', 'left', 1, "The content exceeds the block's fixed height."])]
    #[TestWith(['ABCDEFG', 'right', 0, self::WIDTH_ERROR])]
    #[TestWith(['ABCDEFG', 'right', 1, self::WIDTH_ERROR])]
    #[TestWith(['ABC', 'right', 1, "The content exceeds the block's fixed height."])]
    #[TestWith(['ABC', 'left', 1, self::WIDTH_ERROR])]
    #[TestWith(['ABCDEFG<div style="page:Q">Q</div>', 'right', 1, "The content exceeds the block's fixed height."])]
    public function testWhenBothSidesFailTheOpeningDeterminesWhichErrorToReport(
        string $opening,
        string $wider,
        int $minimum,
        string $message,
    ): void {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 60px } @page N:'.$wider.' { width:30px }</style>'
            .'<div style="min-height:'.$minimum.'px">'.$opening
            .'<div style="page:N;width:20px;height:20px">XYZ</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html($html);
    }

    #[TestWith(['height:20px', "The content exceeds the block's fixed height."])]
    #[TestWith(['width:20px', self::WIDTH_ERROR])]
    public function testCoverTrialsPreserveTheValidationErrorOnBothSides(string $style, string $message): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 60px }</style><div style="min-height:1px">ABC'
            .'<div style="page:N;'.$style.'">XY</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html($html);
    }

    #[TestWith(['height:20px'])]
    #[TestWith(['width:20px'])]
    public function testCoverTrialsCanStartTheNamedSectionOnTheWiderSide(string $style): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 60px } @page N:left { width:20px }</style><div style="min-height:1px">ABCDEF'
            .'<div style="page:N;'.$style.'">XY</div></div>';

        self::assertSame([10, 20, 20, 20], array_column(Pdf::html($html)->papers, 'widthPx'));
    }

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
        SectionFailure|string|null $failure,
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
            'invalid width' => [[SectionFailure::Block, self::WIDTH_ERROR], self::WIDTH_ERROR, null],
            'page limit before width' => [[SectionFailure::PageLimit, self::WIDTH_ERROR], SectionFailure::PageLimit, null],
            'page limit after width' => [[self::WIDTH_ERROR, SectionFailure::PageLimit], SectionFailure::PageLimit, null],
            'over the page limit' => [[SectionFailure::PageLimit, [[], []]], SectionFailure::PageLimit, null],
        ];
    }

    private function sections(int $side, array|SectionFailure|string $lastSection, int &$measured): Generator
    {
        yield [];
        for ($section = 1; $section <= self::SECTIONS; ++$section) {
            yield static function (array $remaining) use ($side, $section, $lastSection, &$measured): array|SectionFailure|string {
                ++$measured;
                if ($section === self::SECTIONS) {
                    return $lastSection;
                }

                return [[$side], array_map(static fn (int $height) => max(0, $height - 50), $remaining)];
            };
        }
    }
}
