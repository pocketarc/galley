<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\AnPlusB;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\PdfWriter;

final class RepeatingPageSizeTest extends TestCase
{
    private const string PAGES = '@page {size:40px 20px; margin:0}';

    #[TestWith(['1', true])]
    #[TestWith(['2', false])]
    #[TestWith(['3', false])]
    #[TestWith(['4', false])]
    #[TestWith(['odd', true])]
    #[TestWith(['even', true])]
    #[TestWith(['n', true])]
    #[TestWith(['n+2', true])]
    #[TestWith(['n+3', false])]
    #[TestWith(['2n+3', true])]
    #[TestWith(['2n+4', false])]
    #[TestWith(['2n+5', false])]
    #[TestWith(['2n-7', true])]
    #[TestWith(['3n-7', false])]
    #[TestWith(['3n+1', false])]
    #[TestWith(['0n+1', true])]
    #[TestWith(['0n+2', false])]
    #[TestWith(['-n+1', true])]
    #[TestWith(['-n+2', false])]
    #[TestWith(['-2n+3', false])]
    #[TestWith(['-3n-1', true])]
    #[TestWith(['2n-2147483648', true])]
    #[TestWith(['2147483647n+1', false])]
    public function testNthMatchesRepeatEveryTwoSheetsAfterTheCover(string $expression, bool $repeats): void
    {
        $formula = AnPlusB::parse($expression);
        self::assertNotNull($formula);
        self::assertSame($repeats, $formula->repeatsBySideAfterCover());
    }

    #[TestWith(['@page:nth(1) {width:30px}'])]
    #[TestWith(['@page:nth(even) {width:20px} @page:nth(2n+3) {height:60px}'])]
    #[TestWith(['@page:nth(n+2):nth(odd) {margin-left:10px}'])]
    #[TestWith(['@page:first:nth(3n+1) {width:20px}'])]
    #[TestWith(['@page:first:right:nth(3n+1) {height:40px}'])]
    #[TestWith(['@page:blank:nth(4) {height:40px}'])]
    #[TestWith(['@page:nth(4) {background:navy} @page:nth(n+2) {width:20px}'])]
    #[TestWith(['@page {--w:40px; width:var(--w)} @page:nth(even) {--w:20px}'])]
    public function testThePlannerSkipsTheExtraPassWhenSizesRepeatBySide(string $rule): void
    {
        $flow = Flow::read('<style>'.self::PAGES.$rule.'</style>A', new Paper());
        self::assertFalse($flow->sizeMayVaryByPosition());
    }

    #[TestWith(['@page:nth(2) {width:30px}'])]
    #[TestWith(['@page:nth(3) {width:30px}'])]
    #[TestWith(['@page:nth(n+4) {height:40px}'])]
    #[TestWith(['@page:nth(-n+3) {height:40px}'])]
    #[TestWith(['@page:nth(even):nth(3n+1) {width:20px}'])]
    #[TestWith(['@page:nth(odd) {height:40px} @page:nth(4) {margin-left:10px}'])]
    #[TestWith(['@page {--w:40px; width:var(--w)} @page:nth(4) {--w:20px}'])]
    public function testThePageSizeCanChangeOnALaterSheetOnTheSameSide(string $rule): void
    {
        $flow = Flow::read('<style>'.self::PAGES.$rule.'</style>A', new Paper());
        self::assertTrue($flow->sizeMayVaryByPosition());
    }

    public function testTheSectionPlannerUsesDifferentSizesForFacingPages(): void
    {
        $rules = self::PAGES.'@page:nth(even) {width:20px} p {page:Report} p+p {break-before:page}';
        $html = '<style>'.$rules.'</style><p>A</p><p>B</p><p>C</p><p>D</p>';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->sizeMayVaryByPosition());
        self::assertTrue($flow->needsSectionPlan());
        self::assertSame([40, 20, 40, 20], array_column(Pdf::html($html)->papers, 'printableWidthPx'));
    }

    public function testNamedAndBlankSheetsCanHaveDifferentStylesAtTheSamePosition(): void
    {
        $css = self::PAGES.'@page:nth(3n+1) {width:132px; background:lime} @page:nth(4) {height:144px}'
            .'@page:blank:nth(even) {width:110px; background:red} @page Notes {width:160px; background:blue}'
            .'@page Report {height:128px}';
        $flow = Flow::read('<style>'.$css.'</style>A', new Paper());
        foreach ([
            ['', 132, 144, '00ff00'],
            ['Notes', 160, 144, '0000ff'],
            [null, 110, 144, 'ff0000'],
            ['Report', 132, 128, '00ff00'],
            ['', 132, 144, '00ff00'],
        ] as [$name, $width, $height, $color]) {
            $paper = $flow->paperFor($name, 3, perSheet: true);
            self::assertSame([$width, $height], [$paper->printableWidthPx, $paper->printableHeightPx]);
            self::assertSame($color, $flow->pageBackgroundFor($name, 3));
        }
    }

    public function testGalleyAppliesTheCorrectRulesWhenRevisitingAnEarlierSheet(): void
    {
        $css = self::PAGES.'@page:nth(3n+1) {width:132px} @page:nth(4) {width:140px}';
        $flow = Flow::read('<style>'.$css.'</style>A', new Paper());
        foreach ([[3, 140], [5, 40], [9, 132], [3, 140], [1, 40], [9, 132]] as [$index, $width]) {
            self::assertSame($width, $flow->paperFor('', $index, perSheet: true)->printableWidthPx);
        }
    }

    public function testRepeatedLookupsInALongDocumentKeepMemoryUseBounded(): void
    {
        $css = '@page {background:navy} @page:nth(odd) {background:lime} @page:nth(3n) {background:blue}';
        $flow = Flow::read('<style>'.$css.'</style>A', new Paper());
        for ($i = 0; $i < 6; ++$i) {
            $flow->pageBackgroundFor('', $i);
        }
        $before = memory_get_usage();
        for ($i = 6; $i < PdfWriter::MAX_PAGES; ++$i) {
            $flow->pageBackgroundFor('', $i);
        }

        self::assertLessThan(64 * 1024, memory_get_usage() - $before);
    }

    public function testFirstAndLaterSheetsOnTheSameSideHaveDifferentStyles(): void
    {
        $css = self::PAGES.'@page:nth(odd) {background:lime} @page:first {background:yellow}';
        $flow = Flow::read('<style>'.$css.'</style>A', new Paper());
        self::assertSame('ffff00', $flow->pageBackgroundFor('', 0));
        self::assertSame('00ff00', $flow->pageBackgroundFor('', 2));
        self::assertSame('ffff00', $flow->pageBackgroundFor('', 0));
    }

    public function testEquivalentPageSelectorsProduceTheSamePdf(): void
    {
        $render = static fn (string $rules) => Pdf::html('<style>'.self::PAGES.$rules.'</style>ABCDEFGHIJKLMNOPQRSTUVWXYZ')->output();
        $bySide = '@page:first {width:10px} @page:left {width:30px} @page:right {width:20px}';
        $byPosition = '@page:nth(1) {width:10px} @page:nth(even) {width:30px} @page:nth(2n+3) {width:20px}';
        self::assertSame($render($bySide), $render($byPosition));
    }
}
