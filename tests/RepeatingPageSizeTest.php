<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\AnPlusB;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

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

    public function testEquivalentPageSelectorsProduceTheSamePdf(): void
    {
        $render = static fn (string $rules) => Pdf::html('<style>'.self::PAGES.$rules.'</style>ABCDEFGHIJKLMNOPQRSTUVWXYZ')->output();
        $bySide = '@page:first {width:10px} @page:left {width:30px} @page:right {width:20px}';
        $byPosition = '@page:nth(1) {width:10px} @page:nth(even) {width:30px} @page:nth(2n+3) {width:20px}';
        self::assertSame($render($bySide), $render($byPosition));
    }
}
