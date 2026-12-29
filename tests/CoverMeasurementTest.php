<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\Text;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use ReflectionProperty;

final class CoverMeasurementTest extends TestCase
{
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
        $flow = Flow::read($html, new Paper(), $font);
        $document = (new ReflectionProperty($flow, 'document'))->getValue($flow);
        $document->registerNodeClass(Text::class, CountedLayoutText::class);
        CountedLayoutText::$released = 0;

        $pages = iterator_to_array(TextLayout::pages($flow));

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
    #[TestWith([400, 2807, 'page:N;width:9px', 'must fit within the available width', 'Y', '@page :right { height:7px }'])]
    public function testAnInvalidBlockDoesNotCauseTheEntireCoverToRewrap(
        int $lines,
        int $height,
        string $size,
        string $error,
        string $prefix = '',
        string $rules = '',
    ): void {
        $html = '<style>html { font-size:5px } @page { size:4px '.$height.'px; margin:0 }'.$rules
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

    #[TestWith([202])]
    #[TestWith([402])]
    #[TestWith([802])]
    public function testASecondFallbackOnlyRemeasuresTheLastEligibleCoverLines(int $lines): void
    {
        $line = str_repeat('Z', $lines);
        $html = '<style>html { font-size:5px } @page { size:4px 28px; margin:0 } @page :right { height:7px }'
            .'@page :first { width:'.(3 * $lines).'px; height:'.(7 * ($lines + 1)).'px }</style>'
            .'A<div style="break-inside:avoid;break-after:avoid">'.str_repeat($line, $lines).'</div>'
            .'X<div style="height:28px">Y</div>';

        $expected = [['A', ...array_fill(0, $lines - 2, $line)]];
        for ($remaining = 2 * $lines; $remaining > 4; $remaining -= 5) {
            $expected[] = ['Z', 'Z', 'Z', 'Z'];
            $expected[] = ['Z'];
        }
        $expected[] = ['Z', 'Z', 'Z', 'Z'];
        $expected[] = ['X'];
        $expected[] = ['Y'];

        $this->assertCoverMeasurements($html, $expected, 20 * $lines);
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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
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
