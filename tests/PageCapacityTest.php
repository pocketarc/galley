<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\Text;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\PageCapacity;
use PocketArc\Galley\Layout\Row;
use PocketArc\Galley\Layout\SectionFailure;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use ReflectionClass;
use ReflectionProperty;

final class PageCapacityTest extends TestCase
{
    #[TestWith([0, 20])]
    #[TestWith([20, 0])]
    public function testAnUnavailableSheetCannotExhaustThePageBudget(int $next, int $following): void
    {
        $capacity = new PageCapacity(2, 20, $next, $following);
        $paper = new Paper(10, 20, 0);
        foreach ([0, 20, 40, 60] as $top) {
            $failure = $capacity->add(new Row($top, $top + 20, $paper, '', PageBreak::Auto, []));
            self::assertSame($top >= 20 + $next ? SectionFailure::Width : null, $failure);
        }
    }

    public function testAnAvailableSheetStillCountsAgainstThePageBudget(): void
    {
        $capacity = new PageCapacity(1, 20, 20, 0);
        $paper = new Paper(10, 20, 0);
        self::assertNull($capacity->add(new Row(0, 20, $paper, '', PageBreak::Auto, [])));
        self::assertSame(SectionFailure::PageLimit, $capacity->add(new Row(20, 40, $paper, '', PageBreak::Auto, [])));
    }

    public function testAMinimumReservesRoomForTheLinesThatFollow(): void
    {
        $capacity = new PageCapacity(2, 20, 40, 20);
        $paper = new Paper(10, 20, 0);
        $first = new Row(0, 20, $paper, '', PageBreak::Auto, []);
        $first->minimumBottom = 40;
        self::assertNull($capacity->add($first));
        self::assertNull($capacity->add(new Row(20, 40, $paper, '', PageBreak::Auto, [])));
        self::assertSame(SectionFailure::PageLimit, $capacity->add(new Row(40, 60, $paper, '', PageBreak::Auto, [])));
    }

    #[TestWith(['height:1px', 'The sheet width and height, including margins, must each be between 4 and 19,200 pixels.'])]
    #[TestWith(['height:10px', 'The page must be at least one character wide and one line high.'])]
    public function testLookaheadStopsAtTheFirstRowOnAnUnavailableSheet(string $rule, string $message): void
    {
        $pages = TextLayout::pages($this->measuredFlow('@page :right { '.$rule.' } @page :first { width:10px; height:40px }'));
        self::assertSame(['A', 'B'], array_column($pages->current(), 'text'));
        self::assertSame(['A', 'B', 'C', 'D', 'E'], array_keys(MeasuredRowText::$rows));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $pages->next();
    }

    #[TestWith(['right'])]
    #[TestWith(['left'])]
    public function testMeasurementStopsWhenNeitherSideCanHoldANamedSection(string $wider): void
    {
        $flow = $this->trackRows('<style>@page { size:10px 40px; margin:0 } @page N:'.$wider.' { width:20px }</style>'
            .'A<div style="page:N;orphans:2">BCDE<br>F<br>G<br>H</div><div style="page:Last">I</div>');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The printable width cannot change at an automatic page break after the second sheet.');
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame(['A', 'BCDE', 'F'], array_keys(MeasuredRowText::$rows));
        }
    }

    public function testTheRejectedSideReachesTheNextSectionWithoutWrappingTheRestOfTheParagraph(): void
    {
        $text = str_repeat('Z', 500_000);
        $flow = Flow::read('<style>@page { size:19000px 6000px; margin:0 } @page N:right { width:10px; height:20px }</style>'
            .'A<div style="page:N">'.$text.'</div><div style="page:Last">B</div>', new Paper());
        $type = new ReflectionClass(TextLayout::class);
        $layout = $type->newInstanceWithoutConstructor();
        $type->getConstructor()->invoke($layout, $flow);
        $sections = $type->getMethod('sections')->invoke($layout, 0);
        $sections->next();
        self::assertSame(SectionFailure::Width, $sections->current()([]));
        $sections->next();
        self::assertSame([[0], []], $sections->current()([]));
        self::assertSame(4, $type->getProperty('rowCount')->getValue($layout));

        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame(['A', $text, 'B'], array_map(static fn (array $page) => implode('', array_column($page, 'text')), $pages));
    }

    public function testSkippingARejectedSideKeepsTheMinimumHeightAcrossTheNextForcedBreak(): void
    {
        $html = '<style>@page { size:50px 100px; margin:0 } @page N:left { width:10px; height:20px }'
            .'@page Last:left { height:60px }</style>A<div style="page:Prep">P</div>'
            .'<div style="page:N">BCDE<div style="min-height:80px">FGHI<div style="page:Last">JKLMN</div></div></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([['A'], ['P'], ['BCDE', 'FGHI'], ['JKLMN']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testAMidSectionBlockThatIsTooTallForBothSidesStopsMeasurement(string $property): void
    {
        $flow = $this->trackRows('<style>@page { size:10px 40px; margin:0 } @page N:right { height:60px }</style>'
            .'A<div style="page:N">BCDE<div style="'.$property.':80px">F</div>G<br>H</div>');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame(['A', 'BCDE', 'F'], array_keys(MeasuredRowText::$rows));
        }
    }

    #[TestWith(['A', 'right', 'B'])]
    #[TestWith(['ABC', 'left', 'DE'])]
    public function testConsecutiveTallBlocksCannotSkipTheShortSheet(string $opening, string $short, string $first): void
    {
        $html = '<style>@page { size:10px 40px; margin:0 } @page N:'.$short.' { height:20px }</style>'
            .$opening.'<div style="page:N"><div style="height:40px">'.$first.'</div><div style="height:40px">X</div>';
        foreach (['', '<div style="width:20px">Z</div>', str_repeat('Z', 12_500)] as $suffix) {
            $flow = $this->trackRows($html.$suffix.'</div>');
            try {
                iterator_to_array(TextLayout::pages($flow));
                self::fail();
            } catch (InvalidArgumentException $error) {
                self::assertSame('The block, including its borders, does not fit in the printable area.', $error->getMessage());
                self::assertSame([$opening, $first, 'X'], array_keys(MeasuredRowText::$rows));
            }
        }
    }

    #[TestWith(['<div style="width:20px">Z</div>'])]
    #[TestWith([null])]
    public function testAnImpossibleBreakSeveralPagesIntoASectionPrecedesALaterError(?string $suffix): void
    {
        $html = '<style>@page { size:10px 40px; margin:0 } @page N:right { height:20px }</style>'
            .'A<div style="page:N">BCDE<div style="height:40px">X</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html($html.($suffix ?? str_repeat('Z', 12_500)).'</div>');
    }

    #[TestWith(['<div style="width:20px">Z</div>', 'The block must fit within the available width'])]
    #[TestWith([null, 'A document can have at most 8,191 pages.'])]
    public function testAnEarlierBreakCanMakeTheLaterErrorReachable(?string $suffix, string $message): void
    {
        $html = '<style>@page { size:10px 60px; margin:0 } @page N:right { height:40px }</style>'
            .'A<div style="page:N">BCDEFGHI<div style="height:60px">X</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html.'</div>', new Paper())));

        self::assertSame([['A'], ['B', 'C'], ['D', 'E'], ['F', 'G', 'H'], ['I'], ['X']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html($html.($suffix ?? str_repeat('Z', 21_000)).'</div>');
    }

    #[TestWith([1, 'does not fit in the printable area'])]
    #[TestWith([60, 'must fit within the available width'])]
    public function testTheMinimumRemainingAfterTheCoverCanMoveTheTallBlock(int $minimum, string $message): void
    {
        $html = '<style>@page { size:10px 60px; margin:0 } @page N:right { height:40px }</style>'
            .'<div style="min-height:'.$minimum.'px">A<div style="page:N">B</div></div>'
            .'<div style="page:N">CD<div style="height:60px">X</div><div style="width:20px">Z</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html($html);
    }

    public function testTheOtherSideStillReachesTheNextSectionWhenOneSideFails(): void
    {
        $html = '<style>@page { size:10px 40px; margin:0 } @page N:left { width:20px }'
            .'@page Last:left { height:20px }</style>A<div style="page:N">BCDE</div>'
            .'<div style="page:Last;height:40px">F</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([['A'], ['BC', 'DE'], ['F']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    #[TestWith(['', 'ABCD'])]
    #[TestWith(['@page :first { height:80px }', 'ABCDE'])]
    #[TestWith(['@page :first { width:20px }', 'ABCDEFGH'])]
    #[TestWith(['@page :first { width:20px }', 'ABCD'])]
    public function testNoCoverBreakCanMoveTwoConsecutiveTallBlocksPastTheShortSheet(string $rule, string $opening): void
    {
        $html = '<style>@page { size:10px 60px; margin:0 } @page :left { height:40px }'.$rule.'</style>'
            .$opening.'<div style="height:60px">B</div><div style="height:60px">X</div>';
        foreach (['', str_repeat('Z', 21_000)] as $suffix) {
            try {
                Pdf::html($html.$suffix);
                self::fail();
            } catch (InvalidArgumentException $error) {
                self::assertSame('The block, including its borders, does not fit in the printable area.', $error->getMessage());
            }
        }
    }

    public function testRewrappingPartOfAWordCannotHideAnEarlierBlockFitError(): void
    {
        $html = '<style>@page { size:20px 20px; margin:0 } @page :right { height:80px } @page :first { width:10px }</style>'
            .'AAAAAAAAA<div style="height:20px">B</div>CC<div style="height:60px">BB</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html($html.str_repeat('Z', 52_000));
    }

    #[TestWith(['', 'ABCDEFGH', 5])]
    #[TestWith(['@page :first { width:20px }', 'ABCDEFGH', 3])]
    public function testAValidCoverBreakPreservesThePageLimit(string $rule, string $opening, int $pages): void
    {
        $html = '<style>@page { size:10px 60px; margin:0 } @page :left { height:40px }'.$rule.'</style>'
            .$opening.'<div style="height:60px">X</div>';
        self::assertCount($pages, Pdf::html($html)->papers);

        $this->expectException(PageLimitExceeded::class);
        Pdf::html($html.str_repeat('Z', 21_000));
    }

    #[TestWith([10, 20, 16_380])]
    #[TestWith([10, 20, 16_381])]
    #[TestWith([20, 10, 32_761])]
    #[TestWith([10, 10, 16_381])]
    public function testAnOversizedBlockStopsCoverMeasurementBeforeThePageLimit(int $width, int $cover, int $length): void
    {
        $flow = $this->trackRows('<style>@page { size:'.$width.'px 40px; margin:0 } @page :first { width:'.$cover.'px }</style>'
            .'A<br>B<div style="height:80px">X</div>'.str_repeat('Z', $length));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame([1, 1, 1], array_map('strlen', array_keys(MeasuredRowText::$rows)));
        }
    }

    #[TestWith(['@page :first { width:20px }'])]
    #[TestWith(['@page :left { height:60px }'])]
    public function testAnInvalidBlockWidthPrecedesThePageLimit(string $rules): void
    {
        $html = '<style>@page { size:10px 40px; margin:0 }'.$rules.'</style>'
            .'A<br>B<div style="width:60px">X</div>'.str_repeat('Z', 25_000);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html($html);
    }

    #[TestWith([10, 20_478])]
    #[TestWith([20, 20_481])]
    public function testTheOpeningSectionStopsAtThePageLimit(int $width, int $capacity): void
    {
        $text = str_repeat('Z', $capacity + 1);
        $flow = $this->trackRows('<style>@page { size:10px 40px; margin:0 } @page :right { height:60px }'
            .'@page :first { width:'.$width.'px }</style>'.$text.'<br>Unread<div style="page:N">Y</div>');

        $this->expectException(PageLimitExceeded::class);
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame([strlen($text)], array_map('strlen', array_keys(MeasuredRowText::$rows)));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAWiderSecondSheetCanBringTheOpeningSectionWithinThePageLimit(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :right { height:60px }'
            .'@page :first { width:10px }</style>'.str_repeat('Z', 40_947).'<div style="page:N">Y</div>';

        self::assertCount(8191, Pdf::html($html)->papers);
    }

    public function testSectionPlanningStopsAtTheFirstRowOnAnInvalidSecondSheet(): void
    {
        $flow = $this->measuredFlow('@page :left { height:10px }', '<div style="page:N">Y</div>');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The page must be at least one character wide and one line high.');
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame(['A', 'B', 'C'], array_keys(MeasuredRowText::$rows));
        }
    }

    #[TestWith([''])]
    #[TestWith(['@page :first { width:10px }'])]
    #[TestWith(['body {page:N}'])]
    #[TestWith(['body {break-before:left}'])]
    #[TestWith(['body {page:N;break-before:right}'])]
    public function testLookaheadIsBoundedWithAPageNameOrStartingSideOnTheFirstSheet(string $rules): void
    {
        $pages = TextLayout::pages($this->measuredFlow('@page :right { width:20px }'.$rules));
        self::assertSame(['A', 'B'], array_column($pages->current(), 'text'));
        self::assertSame(['A', 'B', 'C', 'D', 'E'], array_keys(MeasuredRowText::$rows));
        $pages->next();
        self::assertSame(['C', 'D'], array_column($pages->current(), 'text'));
        self::assertSame(['A', 'B', 'C', 'D', 'E'], array_keys(MeasuredRowText::$rows));
        $pages->next();
        self::assertSame(['E', 'F'], array_column($pages->current(), 'text'));
        self::assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_keys(MeasuredRowText::$rows));
    }

    #[TestWith(['', '<div style="page:N">Y</div>'])]
    #[TestWith(['@page :first { width:10px }', '<div style="page:N">Y</div>'])]
    #[TestWith(['@page :first { width:10px } @page :left { width:30px }', '<div style="page:N">Y</div>'])]
    public function testOpeningMeasurementsStopAtTheUnavailableThirdSheet(string $rules, string $suffix): void
    {
        $flow = $this->measuredFlow('@page :right { width:20px } body {orphans:2}'.$rules, $suffix);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The printable width cannot change at an automatic page break after the second sheet.');
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame(['A', 'B', 'C', 'D', 'E'], array_keys(MeasuredRowText::$rows));
        }
    }

    public function testAnOversizedRowStillStopsLookaheadAtTheUnavailableThirdSheet(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :right { width:10px }</style>'
            .'A<br>B<br>C<br>D<div style="height:41px">E</div><div style="height:41px">F</div>'
            .'<div style="page:N">G</div>';
        $flow = $this->trackRows($html);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The printable width cannot change at an automatic page break after the second sheet.');
        try {
            iterator_to_array(TextLayout::pages($flow));
        } finally {
            self::assertSame(['A', 'B', 'C', 'D', 'E'], array_keys(MeasuredRowText::$rows));
        }
    }

    public function testRewrappingOnAWiderSecondSheetCanAvoidAnUnavailableThirdSheet(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :right { width:10px }</style>ABCDEF';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([['A', 'B'], ['CD', 'EF']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    #[TestWith([0])]
    #[TestWith([1])]
    public function testRewrappingKeepsTheBreaksNeededByLaterNamedSections(int $minimum): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :right { width:10px }'
            .'@page N { width:10px } @page Last:left { height:60px }</style>'
            .'<div style="min-height:'.$minimum.'px">ABCDEF<div style="page:N">GHIJ</div></div>'
            .'<div style="page:Last;height:60px">X</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([['A', 'B'], ['CD', 'EF'], ['G'], ['H', 'I'], ['J'], ['X']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    private function measuredFlow(string $rules, string $suffix = ''): Flow
    {
        $html = '<style>@page { size:10px 40px; margin:0 }'.$rules.'</style>'.implode('<br>', range('A', 'Z')).$suffix;

        return $this->trackRows($html);
    }

    private function trackRows(string $html): Flow
    {
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, MeasuredRowText::class);
        MeasuredRowText::$rows = [];

        return $flow;
    }
}

final class MeasuredRowText extends Text
{
    public static array $rows = [];

    public function __destruct()
    {
        self::$rows[$this->data] = true;
    }
}
