<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TransparentBackgroundTest extends PaginationTestCase
{
    #[TestWith(['background-color:TrAnSpArEnT'])]
    #[TestWith(['background:transparent'])]
    #[TestWith(['background:none'])]
    #[TestWith(['background:initial'])]
    #[TestWith(['background:unset'])]
    #[TestWith(['background-color:initial'])]
    #[TestWith(['background-color:unset'])]
    public function testClearAllBackgroundsWithoutChangingTextOrPageBreaks(string $reset): void
    {
        $css = '@page {size:60px 40px; margin:0} body {color:navy}';
        $body = '<section><p>A<mark>BCDEFGHIJKLMNOPQRSTUV</mark>W</p></section>';
        $plain = '<section><p>ABCDEFGHIJKLMNOPQRSTUVW</p></section>';
        $rules = $css.'@page {background:yellow; '.$reset.'} body, section, p, mark {background:red; '.$reset.'}'
            .'mark {color:inherit}';
        $this->assertPdfPages($rules, $body, ['ABCDEFGHIJKL', 'MNOPQRSTUVW']);
        self::assertSame(Pdf::html('<style>'.$css.'</style>'.$plain)->output(),
            Pdf::html('<style>'.$rules.'</style>'.$body)->output());
    }

    public function testAnInactiveResetLeavesTheDefaultHighlightInPlace(): void
    {
        $body = '<mark>A</mark>';
        $css = '<style>@media screen { mark {background-color:transparent} }</style>';
        self::assertSame(Pdf::html($body)->output(), Pdf::html($css.$body)->output());
    }

    public function testClearingASpanLeavesTheEnclosingHighlightVisible(): void
    {
        $css = '<style>span {background:navy} mark {background:transparent; color:inherit}</style>';
        $reference = '<p><span>ABC</span></p>';
        $actual = '<p><span>A<mark>B</mark>C</span></p>';
        self::assertSame(Pdf::html($css.$reference)->output(), Pdf::html($css.$actual)->output());
    }

    public function testTransparentStillCompetesInTheCascade(): void
    {
        $css = '<style>#gate {background:none!important} mark {background-color:green!important}'
            .'i {background:transparent; background-color:currentColor}</style>';
        $html = '<p><mark id="gate" style="background:orange">A</mark><i>B</i></p>';
        $reference = '<p>A<i style="background:black">B</i></p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($css.$html)->output());
    }

    public function testAResetOnTheCoverLeavesLaterPageRulesAlone(): void
    {
        $html = '<style>@page {background:navy} @page:first {background:none}'
            .'@page:left {background-color:transparent!important} @page Notes {background:red}</style>A';
        $flow = Flow::read($html, new Paper());
        self::assertNull($flow->pageBackgroundFor('', 0));
        self::assertNull($flow->pageBackgroundFor('Notes', 1));
        self::assertSame('000080', $flow->pageBackgroundFor('', 2));
        self::assertSame('ff0000', $flow->pageBackgroundFor('Notes', 2));
        self::assertFalse($flow->needsSectionPlan());
    }

    #[TestWith(['<mark style="background-color:none">A</mark>'])]
    #[TestWith(['<span style="color:transparent">A</span>'])]
    #[TestWith(['<span style="background:transparent red">A</span>'])]
    #[TestWith(['<section style="background:rgba(0,0,0,.5,.5)">A</section>'])]
    #[TestWith(['<br style="background:transparent">'])]
    #[TestWith(['<style>@page {@top-center {background-color:none}}</style>A'])]
    public function testUnsupportedValuesAndContextsStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
