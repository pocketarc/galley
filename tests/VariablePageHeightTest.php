<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\Text;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use ReflectionProperty;

final class VariablePageHeightTest extends TestCase
{
    private const string PAGES = '@page :right { size:112px 48px; margin:4px 8px }'
        .'@page :left { size:104px 96px; margin:8px 4px }';

    private const string TALL_RIGHT = '@page { size:96px 40px; margin:0 }'
        .'@page :right { height:80px } @page :first { height:40px }';

    #[TestWith(['A<br>B<br>C', ['AB', 'C']])]
    #[TestWith(['A<br>B<br>C<br>D<br>E<br>F<br>G', ['AB', 'CDE', 'FG']])]
    #[TestWith(['A<p style="width:96px;break-before:avoid;break-after:avoid">H</p>B', ['A', 'HB']])]
    public function testPdfBreaksAfterANarrowCover(string $body, array $expected): void
    {
        $this->assertPdfPages('@page { size:96px 60px; margin:0 } @page :right { height:40px }'
            .'@page :first { width:48px }', $body, $expected);
    }

    public function testAWideBlockStaysOnTheCoverWhenAHalfWidthBlockMovesToTheNextPage(): void
    {
        $this->assertPdfPages('@page { size:48px 40px; margin:0 } @page :first { size:97px 100px }',
            'A<br>B<div style="width:97px;break-after:avoid">C</div>'
            .'<div style="width:50%">D<br>E<br>F</div>', ['ABC', 'DE', 'F']);
    }

    public function testAnEarlyFallbackCannotLeaveAWideBlockOnTheThirdPage(): void
    {
        $this->assertPdfPages('@page { size:48px 40px; margin:0 } @page :first { size:97px 120px }',
            'A<div style="break-inside:avoid">B<br>C<div style="width:97px;break-after:avoid">D</div>'
            .'<div style="width:50%">E<br>F<br>G</div></div>', ['ABCD', 'EF', 'G']);
    }

    #[TestWith(['A<p style="break-after:avoid">H</p>B', ['AH', 'B']])]
    #[TestWith(['A<p style="width:96px;break-before:avoid;break-after:avoid">H</p>B', ['A', 'H', 'B']])]
    public function testHeadingBreaksWhenTheNextSheetCanOnlyFitOneLine(string $body, array $expected): void
    {
        $this->assertPdfPages('@page { size:96px 20px; margin:0 } @page :first { size:48px 40px }',
            $body, $expected);
    }

    public function testEachNotesSectionStartsOnTheRight(): void
    {
        $section = 'A<p style="break-after:avoid">H</p>B<br>C'
            .'<div style="page:Notes;height:60px">X</div><div style="page:Pad">Z</div>';
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page Notes:right { height:60px }',
            str_repeat($section, 100), array_merge(...array_fill(0, 100, ['AH', 'BC', 'X', 'Z'])));
    }

    public function testANamedSectionEndsOnTheLeftWhenItsLastBlockIsOnePixelTooTallForTheRight(): void
    {
        $page = str_repeat('Z', 100);
        $this->assertPdfPages('@page { size:10px 2000px; margin:0 } @page N:left { height:2001px }',
            'A<div style="page:N">'.str_repeat($page, 4).'<div style="height:2001px">X</div></div>',
            ['A', $page, $page, $page, $page, 'X']);
    }

    #[TestWith(['<div style="height:40px">AB</div>', 'Y', ['XY']])]
    #[TestWith(['AB', '<div style="height:21px">Y</div>', ['X', 'Y']])]
    public function testTheBlocksAroundATallBlockDetermineWhichSideEndsTheSection(
        string $before,
        string $after,
        array $ending,
    ): void {
        $left = str_repeat('Z', 101);
        $right = str_repeat('Z', 100);
        $this->assertPdfPages('@page { size:10px 2000px; margin:0 } @page N:left { height:2021px }',
            'A<div style="page:N">'.str_repeat('Z', 400).$before.'<div style="height:2001px">X</div>'.$after.'</div>',
            ['A', $left, $right, $left, str_repeat('Z', 98).'AB', ...$ending]);
    }

    #[TestWith([10])]
    #[TestWith([900])]
    public function testANamedSectionFitsWrappedLinesBetweenFixedHeightBlocks(int $n): void
    {
        $height = 20 * $n;
        $left = str_repeat('Z', $n + 1);
        $right = str_repeat('Z', $n);

        $this->assertPdfPages('@page { size:10px '.$height.'px; margin:0 } @page N:left { height:'.($height + 21).'px }',
            'A<div style="page:N"><div style="height:21px">A</div>'.str_repeat('Z', 12 * $n)
            .'<div style="height:'.($height + 1).'px">X</div><div style="height:21px">Y</div></div>',
            [
                'A', 'A'.$right,
                $right, $left, $right, $left, $right, $left, $right, $left, $right, $left,
                str_repeat('Z', $n - 5), 'X', 'Y',
            ]);
    }

    #[TestWith(['left', 'A', ['A', '1234567890', 'X']])]
    #[TestWith(['right', 'A<div style="page:Pad">Z</div>', ['A', 'Z', '1234567890', 'X']])]
    public function testWrappedLinesCountTowardTheMinimumHeightAcrossPageNames(
        string $side,
        string $prefix,
        array $expected,
    ): void {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:80px } @page B:'.$side.' { width:48px }',
            $prefix.'<div style="page:B;min-height:80px">1234567890<div style="page:C">X</div></div>', $expected);
    }

    public function testTheMinimumHeightCanChangeWhichSideAnEarlierSectionEndsOn(): void
    {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:80px } @page B:right { width:48px }',
            'A<p style="break-after:avoid">H</p>B<br>C'
            .'<div style="page:B;min-height:80px">1234567890<div style="page:C">X</div></div>',
            ['AH', 'BC', '1234567890', 'X']);
    }

    public function testNestedMinimumHeightsCanEndOnDifferentSheets(): void
    {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:120px }'
            .'@page B:left { width:48px } @page D { height:20px }',
            'A<div style="page:B;min-height:120px">Y<div style="min-height:80px">1234567890'
            .'<div style="page:C">X</div></div><div style="page:D">Z</div></div>',
            ['A', 'Y1234567890', 'X', 'Z']);
    }

    public function testARewrapCanReduceTheMinimumHeightRemainingAfterAForcedBreak(): void
    {
        $this->assertPdfPages('@page { size:48px 80px; margin:0 } @page :first { size:96px 20px }'
            .'@page C:right { height:40px } @page C:left { height:60px }',
            'A<div style="min-height:80px">1234567890<div style="page:C">X</div></div>',
            ['A', '1234567890', 'X']);
    }

    #[TestWith(['@page C:right { height:20px } @page C:left { height:40px }'])]
    #[TestWith(['@page C { height:20px }'])]
    public function testAnAvoidedBlockSplitsOnTheCoverToMeetTheMinimumHeightAcrossSections(string $rules): void
    {
        $this->assertPdfPages('@page { size:96px 120px; margin:0 } @page :first { width:10px }'.$rules,
            '<div style="min-height:120px">A<div style="break-inside:avoid">BCDEFG</div>'
            .'<div style="page:C">X</div></div>', ['ABCDEF', 'G', 'X']);
    }

    public function testCoverTrialsSupportAMinimumHeightThatStartsAfterTheCoverAndSpansSections(): void
    {
        $this->assertPdfPages('@page { size:20px 60px; margin:0 } @page :first { width:10px; height:40px }'
            .'@page N:right { height:20px }',
            'ABCD<div style="min-height:40px">Y<div style="page:N;height:40px">Z</div></div>', ['A', 'BCD', 'Y', 'Z']);
    }

    #[TestWith([200])]
    #[TestWith([1600])]
    public function testTheParagraphFillsTheCoverWhenItsMinimumHeightEndsOnTheLastLine(int $n): void
    {
        $height = 3 * $n;
        $text = str_repeat('Z', 3 * $n);

        $this->assertPdfPages('html {font-size:2px} @page {size:12px 4px;margin:0} @page :first {size:4px '.$height.'px}',
            '<div style="min-height:'.$height.'px;break-after:avoid">'.$text.'</div>X',
            [$text, 'X']);
    }

    #[TestWith([200, 600, Font::Courier, 1, ''])]
    #[TestWith([1600, 4800, Font::Courier, 1, ''])]
    #[TestWith([1600, 4800, Font::Courier, 3, '<br>'])]
    #[TestWith([1600, 4888, Font::TimesRoman, 3, '<br>'])]
    public function testCoverBreaksInsideTheSameRewrappedLineShareTheLineCount(
        int $lines,
        int $width,
        Font $font,
        int $fullLines,
        string $ending,
    ): void {
        $height = 7 * $lines;
        $html = '<style>html { font-size:5px } @page { size:'.$width.'px 7px; margin:0 }'
            .'@page :first { size:4px '.$height.'px } @page N:left { height:14px }</style>'
            .str_repeat('Z', $fullLines * $lines + 2).$ending.'<div style="page:N;height:14px">X</div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow, $font));

        self::assertSame([['Z'], ...array_fill(0, $fullLines, [str_repeat('Z', $lines)]), ['Z'], ['X']],
            array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertGreaterThanOrEqual(2, CountedLayoutText::$released);
        self::assertLessThanOrEqual(40, CountedLayoutText::$released);
    }

    #[TestWith([200, false])]
    #[TestWith([400, false])]
    #[TestWith([400, true])]
    #[TestWith([400, false, '@page :right { width:8px }'])]
    #[TestWith([800, false, '@page :right { width:8px }'])]
    #[TestWith([400, false, '@page :right { width:8px }', 1200])]
    #[TestWith([800, false, '@page :right { width:8px }', 2400])]
    #[TestWith([400, true, '@page :right { height:6px }'])]
    public function testGalleyRemeasuresOnlyTextThatCanLeaveTheCover(
        int $lines,
        bool $twoBreaks,
        string $third = '',
        int $padding = 0,
    ): void {
        $width = 3 * $lines + $padding;
        $next = 4 + $padding;
        $height = 7 * $lines;
        $line = str_repeat('Z', $lines);
        $body = $twoBreaks
            ? str_repeat($line, $lines - 2).'<div style="break-inside:avoid;break-after:avoid">'.$line.$line.'</div>'
            : '<div style="padding-left:'.$padding.'px;break-after:avoid">'.str_repeat($line, $lines).'</div>';
        $html = '<style>html { font-size:5px } @page { size:'.$next.'px 7px; margin:0 }'.$third
            .'@page :first { width:'.$width.'px; height:'.$height.'px }</style>'.$body.'X';

        $this->assertCoverMeasurements($html, [array_fill(0, $lines, $line), ['X']], ($twoBreaks ? 4 : 2) * $lines);
    }

    #[TestWith([400, 7, ''])]
    #[TestWith([800, 7, ''])]
    #[TestWith([800, 5607, '@page :right { height:14px }'])]
    public function testAnAvoidedParagraphFillsTheCoverWithoutRewrappingEveryCharacter(
        int $lines,
        int $height,
        string $third,
    ): void {
        $line = str_repeat('Z', $lines);
        $html = '<style>html { font-size:5px } @page { size:4px '.$height.'px; margin:0 }'.$third
            .'@page :first { width:'.(3 * $lines).'px; height:'.(7 * ($lines + 1)).'px }</style>'
            .'A<div style="break-inside:avoid;break-after:avoid">'.str_repeat($line, $lines).'</div>X';

        $this->assertCoverMeasurements($html, [['A', ...array_fill(0, $lines, $line)], ['X']], 5 * ($lines + 1));
    }

    #[TestWith([400, 7, 'height:8px', 'does not fit in the printable area'])]
    #[TestWith([800, 7, 'height:8px', 'does not fit in the printable area'])]
    #[TestWith([400, 21, 'height:22px', 'does not fit in the printable area', 'Y'])]
    #[TestWith([400, 7, 'width:8px', 'must fit within the available width'])]
    #[TestWith([800, 7, 'width:8px', 'must fit within the available width'])]
    #[TestWith([400, 140, 'width:8px', 'must fit within the available width'])]
    public function testAnInvalidBlockDoesNotCauseTheEntireCoverToRewrap(
        int $lines,
        int $height,
        string $size,
        string $error,
        string $prefix = '',
    ): void {
        $html = '<style>html { font-size:5px } @page { size:4px '.$height.'px; margin:0 }'
            .'@page :first { width:'.(3 * $lines).'px; height:'.(7 * ($lines + 1)).'px }</style>'
            .'A<div style="break-inside:avoid;break-after:avoid">'.str_repeat('Z', $lines * $lines).'</div>'
            .$prefix.'<div style="'.$size.'">X</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($error);
        try {
            $this->measureCover($html);
        } finally {
            self::assertGreaterThanOrEqual($lines, CoverEndText::$rows);
            self::assertLessThanOrEqual(8 * ($lines + 1), CoverEndText::$rows);
        }
    }

    #[TestWith(['avoid', 400, 1])]
    #[TestWith(['auto', 410, 2])]
    public function testCoverLinesCanMoveWithoutMeasuringTheWholeParagraphAgain(
        string $inside,
        int $secondLines,
        int $moved,
    ): void {
        $line = str_repeat('Z', 400);
        $height = 7 * $secondLines;
        $named = $height + 14;
        $html = '<style>html { font-size:5px } @page { size:4px '.$height.'px; margin:0 }'
            .'@page :first { width:1200px; height:2807px } @page N:left { height:'.$named.'px }</style>'
            .'A<div style="break-inside:'.$inside.';break-after:avoid">'.str_repeat($line, 400).'</div>'
            .'X<div style="page:N;height:'.$named.'px">Y</div>';

        $this->assertCoverMeasurements($html, [
            ['A', ...array_fill(0, 400 - $moved, $line)],
            array_fill(0, $secondLines, 'Z'),
            [...array_fill(0, 400 * $moved - $secondLines, 'Z'), 'X'],
            ['Y'],
        ], 20 * 400);
    }

    public function testAnEarlierCoverBreakCanPutANamedSectionOnTheRequiredSide(): void
    {
        $this->assertPdfPages('html { font-size:5px } @page { size:4px 14px; margin:0 }'
            .'@page :first { width:30px } @page N:left { height:42px }',
            'A<div style="break-inside:avoid;break-after:avoid">ZZZZZZZZZZ</div>X<div style="page:N;height:42px">Y</div>',
            ['A', 'ZZ', 'ZZ', 'ZZ', 'ZZ', 'ZZ', 'X', 'Y']);
    }

    #[TestWith([1204])]
    #[TestWith([1208])]
    public function testCoverMeasurementsUseTheNestedWidthEvenWhenTheParentOnlyFitsOnTheCover(int $margin): void
    {
        $line = str_repeat('Z', 400);
        $html = '<style>html { font-size:5px } @page { size:2408px 7px; margin:0 }'
            .'@page :right { width:8px } @page :first { width:4800px; height:2800px }</style>'
            .'<div style="width:50%;margin-right:'.$margin.'px"><div style="padding-left:1200px;break-after:avoid">'
            .str_repeat($line, 400).'</div></div>X';

        $this->assertCoverMeasurements($html, [array_fill(0, 400, $line), ['X']], 800);
    }

    private function assertCoverMeasurements(string $html, array $expected, int $limit): void
    {
        $pages = $this->measureCover($html);

        self::assertSame($expected,
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertGreaterThanOrEqual(count($expected[0]), CoverEndText::$rows);
        self::assertLessThanOrEqual($limit, CoverEndText::$rows);
    }

    private function measureCover(string $html): array
    {
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CoverEndText::class);
        CoverEndText::$rows = 0;

        return iterator_to_array(TextLayout::pages($flow));
    }

    public function testTheNarrowestGlyphsFitOnTheSecondSheetWithADiscardedSpace(): void
    {
        $line = "''''";
        $html = '<style>html { font-size:5px } @page { size:4px 22px; margin:0 }'
            .'@page :right { width:8px } @page :first { width:5px; height:35px }</style>'
            .'A<div style="break-inside:avoid">B<div style="break-inside:avoid;break-after:avoid">'
            .$line.' '.$line.' '.$line.'</div><div style="height:1px"></div></div>';

        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper()), Font::TimesRoman));

        self::assertSame([['A', 'B'], [$line, $line, $line]],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([true, true, false], array_column($pages[1], 'spaceAfter'));
    }

    #[TestWith([10, 7])]
    #[TestWith([17, 9])]
    #[TestWith([100, 71])]
    public function testGalleyReportsTheBlockWidthErrorBeforeTheErrorInALaterNamedSection(int $width, int $words): void
    {
        $html = '<style>html { font-size:4px } @page { size:8px 15px; margin:0 }'
            .'@page :right { width:'.$width.'px } @page :first { height:20px }</style>'
            .'<div style="min-height:5px"><div style="width:'.$width.'px">'.str_repeat('ab ', $words).'</div>'
            .'<div style="page:A;height:20px">X</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html($html);
    }

    public function testGalleyReportsTheFixedHeightErrorWhenTheLastCoverBreakFails(): void
    {
        $html = '<style>html { font-size:4px } @page { size:6px 10px; margin:0 }'
            .'@page :first { size:5px 20px } @page :right { height:20px }</style>'
            .'ABCDEFGH<div style="width:5px;height:10px;break-before:avoid">ABCDE</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The content exceeds the block's fixed height.");
        Pdf::html($html);
    }

    public function testRewrappedLineCountsPreserveTheWidthErrorBeforeAnUnavailableThirdSheet(): void
    {
        $html = '<style>html { font-size:4px } @page { size:12px 55px; margin:0 }'
            .'@page :right { width:42px } @page :first { width:9px; height:20px }</style>'
            .str_repeat('Z', 48).'<div style="width:15px">Y</div>X<br>Y<br>Z';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html($html);
    }

    #[TestWith([200, 30, 12000])]
    #[TestWith([1600, 30, 12000])]
    #[TestWith([1600, 27, 12000])]
    #[TestWith([1600, 30, 3600])]
    #[TestWith([1600, 27, 3600])]
    #[TestWith([1600, 30, 600])]
    #[TestWith([1600, 30, 12000, 1])]
    #[TestWith([1600, 26, 12000, 1])]
    #[TestWith([1600, 30, 12000, 0, 1])]
    public function testCoverTrialsReuseRewrappedLinesAfterALeadingRow(
        int $lines,
        int $block,
        int $width,
        int $border = 0,
        ?int $minimum = null,
    ): void {
        $length = 3 * $lines;
        $coverWidth = 4 + 2 * $border;
        $coverHeight = $length + 3 + 2 * $border;
        $html = '<style>html { font-size:2px } @page { size:'.$width.'px 30px; margin:0 } @page :right { height:20px }'
            .'@page :first { width:'.$coverWidth.'px; height:'.$coverHeight.'px }</style>'
            .'X<div style="min-height:'.($minimum ?? $length).'px;border:'.$border.'px solid red;break-after:avoid">'
            .str_repeat('Z', $length).'</div>'
            .'<div style="height:'.$block.'px">B</div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        $onCover = $block === 30 ? $lines : $lines - 1;
        self::assertSame([
            ['X', ...array_fill(0, $onCover, 'ZZZ')],
            $block === 30 ? ['B'] : ['ZZZ', 'B'],
        ], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertGreaterThanOrEqual(3, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * 3, CountedLayoutText::$released);
    }

    #[TestWith([200])]
    #[TestWith([1600])]
    public function testTheParagraphFillsTheCoverWhenTheNamedSectionMustStartOnTheRight(int $n): void
    {
        $height = 3 * $n;
        $left = $height / 8;
        $right = 2 * $height;
        $text = str_repeat('Z', 3 * $n);

        $this->assertPdfPages('html {font-size:2px} @page {size:12px '.$left.'px;margin:0}'
            .'@page :right {height:'.$right.'px} @page :first {width:4px;height:'.$height.'px} @page N:left {height:3px}',
            '<div style="min-height:'.$height.'px;break-after:avoid">'.$text.'</div>'
            .'<div style="height:'.$left.'px">X</div><div style="page:N;height:6px">Y</div>',
            [$text, 'X', 'Y']);
    }

    #[TestWith([200, 0, 200, ['X']])]
    #[TestWith([1600, 0, 1600, ['X']])]
    #[TestWith([1600, 2, 1600, ['X']])]
    #[TestWith([1600, 3, 1599, ['ZZZ', 'X']])]
    public function testTheSecondSheetNeedsRoomForOneLineFromTheCover(
        int $n,
        int $space,
        int $coverLines,
        array $second,
    ): void {
        $height = 3 * $n;
        $left = $height / 8;
        $html = '<style>html {font-size:2px} @page {size:12px '.$left.'px;margin:0}'
            .'@page :right {height:'.($height / 2).'px} @page :first {width:4px;height:'.$height.'px}'
            .'@page N:left {height:3px}</style><div style="min-height:'.$height.'px;break-after:avoid">'
            .str_repeat('Z', 3 * $n).'</div><div style="height:'.($left - $space).'px">X</div>'
            .'<div style="page:N;height:6px">Y</div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([array_fill(0, $coverLines, 'ZZZ'), $second, ['Y']],
            array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertGreaterThanOrEqual(3, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * 3, CountedLayoutText::$released);
    }

    #[TestWith([200, 1, 12])]
    #[TestWith([1600, 1, 12])]
    #[TestWith([1600, 48, 12])]
    #[TestWith([1600, 1, 12000])]
    public function testCoverTrialsAccountForEveryRowBeforeTheNextNamedSection(int $n, int $lines, int $width): void
    {
        $height = 3 * $n;
        $left = intdiv($height, 8);
        $html = '<style>html {font-size:2px} @page {size:'.$width.'px '.$left.'px;margin:0}'
            .'@page :right {height:'.($height / 2).'px} @page :first {width:4px;height:'.$height.'px}'
            .'@page N:left {height:3px}</style><div style="min-height:'.$height.'px;break-after:avoid">'
            .str_repeat('Z', 3 * $n).'</div><div style="height:'.($left - 3 * $lines).'px">X</div>'
            .implode('<br>', array_fill(0, $lines, 'W')).'<div style="page:N;height:6px">Y</div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([array_fill(0, $n, 'ZZZ'), ['X', ...array_fill(0, $lines, 'W')], ['Y']],
            array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertGreaterThanOrEqual(3 + $lines, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * (3 + $lines), CountedLayoutText::$released);
    }

    #[TestWith([40, '<br>W', 'A'])]
    #[TestWith([160, '<br>W', 'A'])]
    #[TestWith([160, ' W', 'AA'])]
    #[TestWith([160, 'W', 'AAA'])]
    public function testCoverTrialsReuseTheLinesBeforeTheLastTextRun(
        int $lines,
        string $ending,
        string $second,
    ): void {
        $html = '<style>@page { size:30px '.(20 * $lines).'px; margin:0 }'
            .'@page :right { height:'.(40 * $lines).'px } @page :first { width:10px; height:'.(80 * $lines).'px }'
            .'@page N:left { height:20px }</style>'
            .'<div style="min-height:'.(60 * $lines).'px">'.str_repeat('Z', 3 * $lines).'</div>'
            .'<div style="break-inside:avoid">'.str_repeat('A', $lines).$ending.'</div>'
            .str_repeat('D', 6 * $lines).'<div style="page:N;height:40px">Y</div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([
            [...array_fill(0, 3 * $lines, 'Z'), ...array_fill(0, $lines - strlen($second), 'A')],
            [$second],
            ['W', ...array_fill(0, 2 * $lines - 1, 'DDD')],
            ['DDD'],
            ['Y'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertGreaterThanOrEqual(5, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * 5, CountedLayoutText::$released);
    }

    public function testAnEarlierCoverBreakCanMoveTheLastLineWithItsRemainingMinimumHeight(): void
    {
        $this->assertPdfPages('@page {size:30px 60px;margin:0} @page :right {height:140px}'
            .'@page :first {width:10px;height:180px} @page N:left {height:20px}',
            '<div style="min-height:180px">ABCDEFGHIJKL</div><div style="height:60px">S</div>'
            .'<div style="page:N;height:40px">X</div>', ['A', 'BCDEFGHIJ', 'KL', 'S', 'X']);
    }

    public function testAMinimumHeightCanSpanSeveralSectionsAndBothSidesOfTheSheet(): void
    {
        $this->assertPdfPages('@page { size:96px 40px; margin:0 } @page B { height:160px }'
            .'@page B:left { width:48px } @page D { height:60px }',
            'A<div style="page:B;min-height:160px">1234567890<div style="page:C">X<br>Y<br>Z</div>'
            .'<div style="page:D">D</div></div>', ['A', '1234567890', 'XY', 'Z', 'D']);
    }

    public function testTheFinalFragmentMustStillSatisfyTheMinimumHeight(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<div style="page:B;min-height:80px">1234567890<div style="page:C">X</div></div>',
            pageRules: '@page { size:96px 40px; margin:0 } @page B { height:80px } @page B:right { width:48px }');
    }

    public function testAHeadingCanStayOnTheCoverToAvoidTwoExtraSheets(): void
    {
        $rules = '@page { size:96px 80px; margin:0 } @page :right { height:60px } @page :first { height:40px }';
        $body = 'B<br>C<br>D<br>E<br>F<br>G<br>I<div style="height:80px">X</div>';

        $this->assertPdfPages($rules, 'A<p style="break-after:avoid">H</p>'.$body, ['AH', 'BCDE', 'FGI', 'X']);
        $this->assertPdfPages($rules, 'A<p style="break-before:page;break-after:avoid">H</p>'.$body,
            ['A', 'HB', 'C', 'DEFG', 'I', 'X']);
    }

    public function testATieWithTheLastPossibleBreakCanMoveAHeadingToTheNextSheet(): void
    {
        foreach ([48, 96, 192] as $width) {
            $pages = $this->pages('A<p style="break-before:avoid;break-after:avoid">H</p>B<br>C<br>D'
                .'<div style="height:60px">X</div>', '@page :first { width:'.$width.'px }',
                '@page { size:96px 40px; margin:0 } @page :left { height:60px }');

            self::assertSame([
                ['A'], ['H', 'B', 'C'], ['D'], ['X'],
            ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        }
    }

    #[TestWith(['@page :right { height:40px }'])]
    #[TestWith(['@page :first { height:40px }'])]
    public function testARewrapCannotLeaveAWideHeadingOnTheCover(string $height): void
    {
        $pages = $this->pages('A<p style="width:96px;break-before:avoid;break-after:avoid">H</p>B',
            $height.'@page :first { width:48px }', '@page { size:96px 60px; margin:0 }');

        self::assertSame([
            [['A', 0, 14]],
            [['H', 0, 14], ['B', 0, 34]],
        ], $this->lines($pages));
    }

    public function testARewrapCanLeaveTheWideHeadingAloneToHonorTheNextBreak(): void
    {
        $pages = $this->pages('A<p style="width:96px">H</p><p style="break-after:avoid">B</p>C',
            pageRules: '@page { size:96px 40px; margin:0 } @page :first { width:48px }');

        self::assertSame([
            ['A'], ['H'], ['B', 'C'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testARewrapCanLeaveOneLineAloneToStartTheNamedSectionOnTheRight(): void
    {
        $pages = $this->pages('A<br>H<br>B<br>C<br>D<div style="page:Notes;height:60px">X</div>',
            '@page Notes:right { height:60px }', '@page { size:96px 40px; margin:0 } @page :first { width:48px }');

        self::assertSame([
            ['A'], ['H'], ['B', 'C'], ['D'], ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    #[TestWith(['<p style="break-after:avoid">C</p>D'])]
    #[TestWith(['C<p style="break-before:avoid">D</p>'])]
    #[TestWith(['<div style="break-inside:avoid">C<br>D</div>'])]
    public function testACoverRewrapCanBreakAfterTheHeadingToStartTheNamedSectionOnTheLeft(string $heading): void
    {
        $this->assertPdfPages('@page { size:40px 60px; margin:0 } @page :first { width:30px; height:100px }'
            .'@page N:right { height:20px }',
            'A<div>BBBBBBBBBB</div>'.$heading.'<div style="page:N;height:60px">X</div>',
            ['ABBB', 'BBBBBBBC', 'D', 'X']);
    }

    public function testACoverBreakCanSaveTwoSheetsWhenTheAvoidedBlockMustSplit(): void
    {
        $this->assertPdfPages('@page { size:40px 40px; margin:0 } @page :first { size:30px 60px }'
            .'@page N:left { height:60px }',
            'A<div style="break-inside:avoid">BBBBBBBBBBBBB</div>C<br>D<div style="page:N;height:60px">X</div>',
            ['ABBBBBB', 'BBBBBBB', 'CD', 'X']);
    }

    #[TestWith([800])]
    #[TestWith([3200])]
    public function testNestedAvoidanceLeavesOneLineOnTheThirdSheet(int $n): void
    {
        $height = 3 * $n;
        $first = str_repeat('Z', 3 * $n);
        $second = str_repeat('B', 3 * $n);

        $this->assertPdfPages('html { font-size:2px } @page { size:4px '.$height.'px; margin:0 }'
            .'@page :left { height:'.($height + 1).'px }',
            $first.'<div style="break-before:avoid;break-inside:avoid"><div style="break-inside:avoid">'
            .$second.'BBB</div></div>',
            [$first, $second, 'BBB']);
    }

    #[TestWith([100, 0, 152, 51, 50])]
    #[TestWith([800, 0, 1202, 401, 400])]
    #[TestWith([800, 21, 1202, 401, 400])]
    #[TestWith([800, 16000, 1202, 401, 400])]
    #[TestWith([800, 16000, 802, 399, 201])]
    #[TestWith([800, 15980, 1202, 401, 400, 'A'])]
    public function testCoverCutsBetweenRewrappedLinesNeedFewPassesToPlaceAFixedBlockOnTheLeft(
        int $n,
        int $minimum,
        int $length,
        int $coverLines,
        int $leftLines,
        string $prefix = '',
    ): void {
        $leftHeight = 10 * $n;
        $text = str_repeat('Z', $length);
        if ($minimum > 0) {
            $text = '<div style="min-height:'.$minimum.'px">'.$text.'</div>';
        }
        $html = '<style>@page { size:20px '.$leftHeight.'px; margin:0 }'
            .'@page :right { height:'.(5 * $n).'px } @page :first { width:10px; height:'.(20 * $n).'px }</style>'
            .$prefix.$text.'<div style="height:'.$leftHeight.'px">X</div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([
            [...str_split($prefix), ...array_fill(0, $coverLines, 'Z')],
            array_fill(0, $leftLines, 'ZZ'),
            ['Z'],
            ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertGreaterThanOrEqual(2, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * 2, CountedLayoutText::$released);
    }

    #[TestWith(['@page { size:48px 40px; margin:0 } @page :first { size:96px 60px }',
        'A<br>B<br>C<div style="break-before:avoid;width:96px;height:40px">Y</div>'])]
    #[TestWith(['@page { size:48px 60px; margin:0 } @page :right { height:40px } @page :first { width:96px }',
        'A<br>B<br>C<br>D<br>E<div style="width:96px;height:60px">Y</div>'])]
    #[TestWith(['@page { size:10px 20px; margin:0 } @page :first { size:96px 60px }',
        'A<div>12345678901234567890</div><div style="width:20px">Y</div><div style="height:40px">X</div>'])]
    public function testTheWidthErrorSurvivesWhenAnotherCoverBreakFailsOnHeight(string $rules, string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');

        $this->pages($body, pageRules: $rules);
    }

    public function testATallBlockCannotHideAWideGlyphAfterTheCover(): void
    {
        $html = '<style>html { font-size:5px } @page { size:4px 14px; margin:0 }'
            .'@page :first { size:24px 63px }</style>A<div>'.str_repeat('iW ', 30).'<br>B</div>'
            .'<div style="height:28px">X</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The next glyph is wider than the block.');
        Pdf::html($html, font: Font::TimesRoman);
    }

    #[TestWith([200, '<div style="width:8px;break-after:avoid">Y</div>'])]
    #[TestWith([800, '<div style="width:8px;break-after:avoid">Y</div>'])]
    #[TestWith([800, '<div style="break-after:avoid">Y<div style="width:8px"></div></div>'])]
    public function testCoverCutsNeedFewPassesWhenABlockIsTooWideForTheNextSheet(int $n, string $block): void
    {
        $height = 3 * $n;
        $html = '<style>html { font-size:2px } @page { size:4px '.$height.'px; margin:0 }'
            .'@page :first { width:8px }</style>'
            .str_repeat('Z', ($n - 1) * 6).$block.'X';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([
            [...array_fill(0, $n - 1, 'ZZZZZZ'), 'Y'],
            ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertGreaterThanOrEqual(3, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * 3, CountedLayoutText::$released);
    }

    #[TestWith([100, 61, 30])]
    #[TestWith([800, 481, 240])]
    public function testCoverCutsNeedFewPassesWithAMinimumHeightAcrossPageNames(
        int $n,
        int $coverLines,
        int $leftLines,
    ): void {
        $coverHeight = 20 * $n;
        $leftHeight = 6 * $n;
        $html = '<style>@page { size:20px '.$leftHeight.'px; margin:0 }'
            .'@page :right { height:'.(3 * $n).'px } @page :first { width:10px; height:'.$coverHeight.'px }</style>'
            .'<div style="min-height:'.$coverHeight.'px">'.str_repeat('Z', intdiv(6 * $n, 5) + 2)
            .'<div style="height:'.$leftHeight.'px">X</div><div style="page:N">Y</div></div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([
            array_fill(0, $coverLines, 'Z'),
            array_fill(0, $leftLines, 'ZZ'),
            ['Z'],
            ['X'],
            ['Y'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        self::assertGreaterThanOrEqual(3, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * 3, CountedLayoutText::$released);
    }

    #[TestWith([100, 159, 2, 37, 12])]
    #[TestWith([800, 1278, 3, 293, 106])]
    public function testParagraphMinimumHeightsApplyAfterASpanningBlockEnds(
        int $n,
        int $coverLetters,
        int $thirdPageLetters,
        int $pairsAfterY,
        int $lastPagePairs,
    ): void {
        $height = 3 * $n;
        $rules = 'html { font-size:2px } @page { size:12px '.intdiv($height, 5).'px; margin:0 }'
            .'@page :first { width:4px; height:'.$height.'px } @page N:left { height:'.$height.'px }'
            .'@page N:right { height:4px } p { page:N; min-height:4px }';
        $body = '<div style="min-height:'.$height.'px">'.str_repeat('Z', intdiv(18 * $n, 5) + 1)
            .'<div style="page:N;height:6px">Y</div></div>'.str_repeat('<p>A<br>B</p>', 2 * $n);
        $left = 'B'.str_repeat('AB', intdiv($n, 2) - 1);

        $this->assertPdfPages($rules, $body, [
            str_repeat('Z', $coverLetters), str_repeat('Z', 2 * $n), str_repeat('Z', $thirdPageLetters),
            'Y'.str_repeat('AB', $pairsAfterY),
            'A', $left, 'A', $left, 'A', $left, 'A', 'B'.str_repeat('AB', $lastPagePairs),
        ]);
    }

    public function testALongCoverUsesBoundedMemoryWhenItsMinimumHeightSpansManyForcedSections(): void
    {
        $coverHeight = 9600;
        $text = str_repeat('Z', 11_526);
        $html = '<style>html {font-size:2px} @page {size:8px 2880px;margin:0}'
            .' @page :right {height:1440px} @page :first {width:4px;height:'.$coverHeight.'px}</style>'
            .'<div style="min-height:'.$coverHeight.'px">'.$text.'<div style="height:2880px">X</div>'
            .str_repeat('<div style="page:N;break-before:page">Y</div>', 320).'</div>';
        $flow = Flow::read($html, new Paper());
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pages = iterator_to_array(TextLayout::pages($flow));
        $allocated = memory_get_peak_usage() - $before;

        self::assertCount(324, $pages);
        self::assertSame($text.'X'.str_repeat('Y', 320), implode(array_column(array_merge(...$pages), 'text')));
        self::assertLessThan(32 * 1024 * 1024, $allocated);
    }

    public function testAForcedSectionCanLeaveAMinimumHeightForTheLastNamedPage(): void
    {
        $rules = 'html { font-size:2px } @page { size:12px 960px; margin:0 }'
            .'@page :first { size:4px 4800px } @page N:left { height:4800px } @page N:right { height:4px }';
        $body = '<div style="min-height:4800px">'.str_repeat('Z', 5761)
            .str_repeat('<div style="break-before:page">Y</div>', 320)
            .'<div style="page:N;height:6px">X</div></div>';

        $this->assertPdfPages($rules, $body, [
            str_repeat('Z', 2559), str_repeat('Z', 3200), 'ZZ', ...array_fill(0, 320, 'Y'), 'X',
        ]);
    }

    public function testCoverTrialsUseLittleMemoryForEachForcedSection(): void
    {
        $flow = Flow::read('<style>@page { size:20px 600px; margin:0 } @page :right { height:300px }'
            .'@page :first { width:10px; height:2000px }</style><div style="min-height:2000px">'.str_repeat('Z', 122)
            .'<div style="height:600px">X</div>'.str_repeat('<div style="page:N;break-before:page">Y</div>', 2000).'</div>',
            new Paper());
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pages = 0;
        foreach (TextLayout::pages($flow) as $page) {
            ++$pages;
        }

        self::assertSame(2004, $pages);
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    #[TestWith([true, ''])]
    #[TestWith([false, ''])]
    #[TestWith([true, 'min-height:1px'])]
    #[TestWith([true, 'min-height:18000px'])]
    #[TestWith([false, 'min-height:18000px'])]
    public function testATallNarrowCoverNeedsFewPassesToStartNotesOnTheLeft(bool $explicitBreaks, string $style): void
    {
        $linesPerPage = 900;
        $body = $explicitBreaks ? str_repeat('A<br>', $linesPerPage + 1).'B' : str_repeat('A', 10 * $linesPerPage + 5).'B';
        $html = '<style>@page { size:96px '.(20 * $linesPerPage).'px; margin:0 }'
            .'@page :first { width:48px } @page Notes:right { height:20px }</style>'
            .'<div style="'.$style.'">'.$body.'<div style="page:Notes;height:40px">X</div></div>';
        $flow = Flow::read($html, new Paper());
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([
            [$explicitBreaks ? 'A' : 'AAAAA'],
            array_fill(0, $linesPerPage, $explicitBreaks ? 'A' : 'AAAAAAAAAA'),
            ['B'],
            ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
        $nodes = $explicitBreaks ? $linesPerPage + 3 : 2;
        self::assertGreaterThanOrEqual($nodes, CountedLayoutText::$released);
        self::assertLessThanOrEqual(20 * $nodes, CountedLayoutText::$released);
    }

    #[TestWith(['A<br>H<br>B<br>'])]
    #[TestWith(['<div style="break-inside:avoid">A<p style="break-before:avoid">H</p>B</div>'])]
    public function testAnEarlierBreakCanBeRequiredForALaterFixedBlock(string $start): void
    {
        $pages = $this->pages($start.'C<br>D<div style="height:60px">X</div>',
            pageRules: '@page { size:96px 40px; margin:0 } @page :left { height:60px }');

        self::assertSame([
            ['A'], ['H', 'B', 'C'], ['D'], ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testAVeryLongAvoidedBlockNeedsLittleMemoryToPlanTheFirstBreak(): void
    {
        $html = '<style>@page { size:10px 1600px; margin:0 } @page :right { height:2000px }</style>'
            .str_repeat('A', 99).'<p style="break-after:avoid">H</p>'
            .'<div style="break-inside:avoid">'.str_repeat('Z', 200000).'</div>';
        $flow = Flow::read($html, new Paper());
        $before = memory_get_usage();
        $pages = TextLayout::pages($flow);
        $first = $pages->current();
        $allocated = memory_get_usage() - $before;

        self::assertSame(array_fill(0, 99, 'A'), array_column($first, 'text'));
        self::assertLessThan(4 * 1024 * 1024, $allocated);
    }

    public function testTiedBreaksPreferTheLaterLineUnlessItDisplacesAFixedBlock(): void
    {
        $body = 'Y<p style="break-after:avoid">H</p>I<br>J<br>K<br>A'
            .'<div style="break-inside:avoid;break-before:avoid">B<br>C<p style="break-before:avoid">D</p></div>E<br>F';
        $rules = '@page { size:96px 80px; margin:0 } @page :right { height:60px } @page :first { height:40px }';

        $short = $this->pages($body.'<div style="height:20px">G</div>', pageRules: $rules);
        $tall = $this->pages($body.'<div style="height:80px">G</div>', pageRules: $rules);

        self::assertSame([
            ['Y'], ['H', 'I', 'J', 'K'], ['A', 'B'], ['C', 'D', 'E', 'F'], ['G'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $short));
        self::assertSame([
            ['Y'], ['H', 'I', 'J', 'K'], ['A'], ['B', 'C', 'D', 'E'], ['F'], ['G'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $tall));
    }

    public function testBreakAfterYieldsToAnIndivisibleBlockOnTheThirdSheet(): void
    {
        foreach ([96, 48, 192] as $width) {
            $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C<br>D<div style="height:60px">X</div>',
                '@page :first { width:'.$width.'px }', self::TALL_RIGHT);

            self::assertSame([
                [['A', 0, 14], ['H', 0, 34]],
                [['B', 0, 14], ['C', 0, 34]],
                [['D', 0, 14], ['X', 0, 34]],
            ], $this->lines($pages));
        }
    }

    #[TestWith(['break-before:page', self::TALL_RIGHT])]
    #[TestWith(['page:Notes', self::TALL_RIGHT])]
    #[TestWith(['page:Notes', '@page { size:96px 40px; margin:0 }'])]
    public function testBreakAfterYieldsToAFixedBlockAcrossAForcedBreak(string $break, string $rules): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C<div style="'.$break.';height:60px">X</div>',
            '@page Notes:right { height:80px } @page Notes:left { height:40px }', $rules);

        self::assertSame([
            ['A', 'H'], ['B', 'C'], ['X'],
        ], array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testTheNamedSectionUsesItsOwnWidthAndMarginsOnEachSide(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C'
            .'<div style="page:Notes;height:60px">123456</div>'
            .'<div style="page:Notes;break-before:page">123456</div>',
            '@page Notes:right { size:60px 88px; margin:4px 6px }'
            .'@page Notes:left { size:112px 56px; margin:8px }', self::TALL_RIGHT);

        self::assertSame([
            [['A', 0, 14], ['H', 0, 34]],
            [['B', 0, 14], ['C', 0, 34]],
            [['12345', 6, 18], ['6', 6, 38]],
            [['123456', 8, 22]],
        ], $this->lines($pages));
    }

    public function testTheNextSectionUsesItsOwnBreaksAfterAFixedBlockAndANamedCover(): void
    {
        $body = 'A<p style="break-after:avoid">H</p>B<br>C<br>D<div style="height:60px">X</div>';
        $pages = $this->pages($body.'<div style="page:Cover">123456</div>'
            .'<div style="page:Notes">A<p style="break-after:avoid">H</p>B<br>C<br>D<br>E<br>F<br>G<br>I'
            .'<div style="height:60px">X</div></div>',
            '@page Cover { size:48px 40px } @page Notes:right { height:40px } @page Notes:left { height:80px }',
            self::TALL_RIGHT);

        self::assertSame([
            ['A', 'H'], ['B', 'C'], ['D', 'X'], ['12345', '6'],
            ['A', 'H'], ['B', 'C', 'D', 'E'], ['F', 'G'], ['I', 'X'],
        ],
            array_map(static fn (array $items) => array_column($items, 'text'), $pages));
    }

    public function testBreakAfterYieldsToAnIndivisibleBlockManySheetsLater(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>'
            .str_repeat('1<br>2<br>3<br>4<br>5<br>6<br>', 10)
            .'B<br>C<br>D<div style="height:60px">X</div>', pageRules: self::TALL_RIGHT);

        $expected = [[['A', 0, 14], ['H', 0, 34]]];
        for ($i = 0; $i < 10; $i++) {
            $expected[] = [['1', 0, 14], ['2', 0, 34]];
            $expected[] = [['3', 0, 14], ['4', 0, 34], ['5', 0, 54], ['6', 0, 74]];
        }
        $expected[] = [['B', 0, 14], ['C', 0, 34]];
        $expected[] = [['D', 0, 14], ['X', 0, 34]];
        self::assertSame($expected, $this->lines($pages));
    }

    public function testPlanningAFixedBlockHundredsOfSheetsLater(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>'
            .str_repeat('1<br>2<br>3<br>4<br>5<br>6<br>', 150)
            .'B<br>C<br>D<div style="height:60px">X</div>', pageRules: self::TALL_RIGHT);

        self::assertGreaterThanOrEqual(303, count($pages));
        self::assertSame(1, count($pages) % 2);
        self::assertSame('AH'.str_repeat('123456', 150).'BCDX', implode(array_column(array_merge(...$pages), 'text')));
    }

    public function testBreakAfterKeepsTheHeadingWithTheNextLineWhenTheRestCanSplit(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">H</p>B<br>C<br>D', pageRules: self::TALL_RIGHT);

        self::assertSame([
            [['A', 0, 14]],
            [['H', 0, 14], ['B', 0, 34]],
            [['C', 0, 14], ['D', 0, 34]],
        ], $this->lines($pages));
    }

    public function testNestedBreakBeforeKeepsTheGroupOnTwoSheetsWhenTheThirdIsNarrower(): void
    {
        $this->assertNestedBreakBefore('@page :right { width:48px } @page :first { width:96px }');
    }

    public function testNestedBreakBeforeKeepsTheGroupOnTwoSheetsWhenTheThirdCannotHoldALine(): void
    {
        $this->assertNestedBreakBefore('@page :right { height:1px } @page :first { height:60px }');
    }

    private function assertNestedBreakBefore(string $overrides): void
    {
        $pages = $this->pages('A<div style="break-inside:avoid">B<br>C<p style="break-before:avoid">D</p>E</div>',
            pageRules: '@page { size:96px 60px; margin:0 } '.$overrides);

        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]],
            [['C', 0, 14], ['D', 0, 34], ['E', 0, 54]],
        ], $this->lines($pages));
    }

    public function testNestedBordersCloseOnlyOnTheLastFragment(): void
    {
        $pages = $this->pages('<div style="border:2px solid red"><p style="border:1px solid blue">'
            .'A<br>B<br>C<br>D<br>E<br>F</p></div>');

        self::assertSame([
            [['A', 11, 21]],
            [['B', 7, 22], ['C', 7, 42], ['D', 7, 62], ['E', 7, 82]],
            [['F', 11, 18]],
        ], $this->lines($pages));
        self::assertSame([7, 8, 7], array_map('count', $pages));
        self::assertContainsEquals(new Rectangle('ff0000', 8, 4, 96, 2), $pages[0]);
        self::assertContainsEquals(new Rectangle('0000ff', 6, 8, 1, 80), $pages[1]);
        self::assertContainsEquals(new Rectangle('0000ff', 10, 24, 92, 1), $pages[2]);
        self::assertContainsEquals(new Rectangle('ff0000', 8, 25, 96, 2), $pages[2]);
    }

    public function testAvoidedGroupsMoveToTheTallerSheetAndSplitBeforeTheShorterOne(): void
    {
        $pages = $this->pages('A<div style="break-inside:avoid">B<br>C<br>D</div>'
            .'<div style="break-inside:avoid">E<br>F<br>G</div>', '@page :left { height:100px }');

        self::assertSame([
            [['A', 8, 18]],
            [['B', 4, 22], ['C', 4, 42], ['D', 4, 62], ['E', 4, 82], ['F', 4, 102]],
            [['G', 8, 18]],
        ], $this->lines($pages));
    }

    public function testAHeadingStaysOnTheCoverWhenMovingItWouldLeaveItAlone(): void
    {
        $pages = $this->pages('<p style="break-after:avoid">A<br>B</p>'
            .'<div style="break-inside:avoid"><p style="break-inside:avoid">C<br>D<br>E</p></div>',
            '@page :left, :right { size:120px 60px; margin:0 } @page :first { height:40px }');

        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]],
            [['C', 0, 14], ['D', 0, 34], ['E', 0, 54]],
        ], $this->lines($pages));
    }

    public function testTheCoverCanMatchTheSecondSheetEvenWhenTheThirdCannotHoldTheBlock(): void
    {
        foreach (['height:40px', 'height:1px', 'width:48px'] as $rule) {
            $pages = $this->pages('A<br>B<p style="break-after:avoid">C<br>D</p>E<div style="height:60px">F</div>',
                '@page :right { '.$rule.' } @page :first { height:80px; width:96px }');

            self::assertSame([
                [['A', 8, 18], ['B', 8, 38], ['C', 8, 58], ['D', 8, 78]],
                [['E', 4, 22], ['F', 4, 42]],
            ], $this->lines($pages));
        }
    }

    public function testAFollowingNameChangeEndsTheSearchForAnAvoidedBreak(): void
    {
        $pages = $this->pages('A<p style="break-after:avoid">B</p>C<div style="page:Notes">123456</div>',
            '@page Notes:right { size:48px 40px; margin:0 } @page Notes:left { size:1px }');

        self::assertSame([
            [['A', 8, 18]],
            [['B', 4, 22], ['C', 4, 42]],
            [['12345', 0, 14], ['6', 0, 34]],
        ], $this->lines($pages));
    }

    public function testAnAvoidedBreakOnTheThirdSheetCannotDisplaceAnIndivisibleBlock(): void
    {
        $pages = $this->pages(str_repeat('O<br>', 6)
            .'<p style="break-after:avoid">A<br>B</p>C<div style="height:60px">D</div>');

        self::assertSame([
            [['A', 8, 18], ['B', 8, 38]],
            [['C', 4, 22], ['D', 4, 42]],
        ], $this->lines(array_slice($pages, 2)));
    }

    public function testAHeadingInANamedSectionDoesNotEndUpAloneOnTheNextSheet(): void
    {
        $pages = $this->pages('First<p style="break-before:page">Second</p>'
            .'<div style="page:Notes"><p style="break-after:avoid">A<br>B<br>C</p>'
            .'<div style="break-inside:avoid"><p style="break-inside:avoid">D<br>E</p></div></div>',
            '@page Notes:right { height:60px } @page Notes:left { height:40px }');

        self::assertSame([
            [['A', 8, 18], ['B', 8, 38], ['C', 8, 58]],
            [['D', 4, 22], ['E', 4, 42]],
        ], $this->lines(array_slice($pages, 2)));
    }

    public function testBreakAfterMovesTheHeadingWithAFixedHeightBlockToTheFourthSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<br>F<br>G<p style="break-after:avoid">H</p>'
            .'<div style="height:40px;background:yellow">I</div>J');

        self::assertSame([
            [['G', 8, 18]],
            [['H', 4, 22], ['I', 4, 42], ['J', 4, 82]],
        ], $this->lines(array_slice($pages, 2)));
        self::assertContainsEquals(new Rectangle('ffff00', 4, 28, 96, 40), $pages[3]);
    }

    public function testBreakAfterYieldsWhenTheMinimumHeightExceedsTheNextSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<div style="min-height:56px;break-after:avoid;background:yellow">'
            .'<p style="min-height:52px">D</p></div>E');

        self::assertSame([
            [['A', 8, 18], ['B', 8, 38]],
            [['C', 4, 22], ['D', 4, 42]],
            [['E', 8, 18]],
        ], $this->lines($pages));
        self::assertContainsEquals(new Rectangle('ffff00', 4, 28, 96, 56), $pages[1]);
    }

    public function testAnIndivisibleBlockCannotSkipTheShorterSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<br>B<br>C<br>D<div style="height:41px">E<br>F</div>');
    }

    #[TestWith([''])]
    #[TestWith(['@page :first { width:48px }'])]
    public function testACoverBreakCannotMoveOneLineJustToSkipTheShortSheet(string $cover): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<br>B<div style="height:60px">X</div>', $cover,
            '@page { size:96px 60px; margin:0 } @page :left { height:20px }');
    }

    public function testOneParagraphRewrapsAfterTheCoverAndFollowsAlternatingHeights(): void
    {
        $pages = $this->pages('<p>12345ABCDEFGHIJabcdefghijKLMNOPQRSTklmnopqrst0123456789UVWXYZabcdZ</p>',
            '@page :first { size:60px 32px; margin:6px }');

        self::assertSame([
            [['12345', 6, 20]],
            [['ABCDEFGHIJ', 4, 22], ['abcdefghij', 4, 42], ['KLMNOPQRST', 4, 62], ['klmnopqrst', 4, 82]],
            [['0123456789', 8, 18], ['UVWXYZabcd', 8, 38]],
            [['Z', 4, 22]],
        ], $this->lines($pages));
        self::assertCount(1, array_unique(array_column(array_merge(...$pages), 'paragraph')));
    }

    private function assertPdfPages(string $rules, string $body, array $expected): void
    {
        $pdf = Pdf::html('<style>'.$rules.'</style>'.$body);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('/<([0-9a-f]+)> Tj/i', $stream, $lines);
            $pages[] = implode(array_map(static fn (string $hex) => rtrim(hex2bin($hex), ' '), $lines[1]));
        }
        self::assertSame($expected, $pages);
    }

    private function pages(string $body, string $css = '', string $pageRules = self::PAGES): array
    {
        $html = '<style>'.$pageRules.$css.'</style>'.$body;

        return iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
    }

    private function lines(array $pages): array
    {
        $lines = [];
        foreach ($pages as $index => $items) {
            $lines[$index] = [];
            foreach ($items as $item) {
                if ($item instanceof TextLine) {
                    $lines[$index][] = [$item->text, $item->leftPx, $item->baselinePx];
                }
            }
        }

        return $lines;
    }
}

final class CountedLayoutText extends Text
{
    public static int $released = 0;

    public function __destruct()
    {
        ++self::$released;
    }
}

final class CoverEndText extends Text
{
    public static int $rows = 0;

    public function __destruct()
    {
        if ($this->data !== 'X') {
            return;
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $layout = $frame['object'] ?? null;
            if ($layout instanceof TextLayout) {
                self::$rows += (new ReflectionProperty($layout, 'rowCount'))->getValue($layout);
                return;
            }
        }
    }
}
