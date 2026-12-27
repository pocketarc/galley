<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedBlockTest extends PaginationTestCase
{
    public function testOriginalBookmarkAndRunningTitleForGeneratedBlocks(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/generated-blocks-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['A4', 22, 42], ['Shipping', 10, 66]], [['Next', 10, 42]]], $this->lines($pages));
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/S /H2 '));
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertSame(1, substr_count($bytes, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('Shipping').'>', $bytes);
        self::assertSame(3, substr_count($bytes, '<'.bin2hex('Shipping').'> Tj'));
    }

    #[TestWith(['before', 'block'])]
    #[TestWith(['before', 'flow block'])]
    #[TestWith(['after', 'flow'])]
    #[TestWith(['after', 'block flow'])]
    public function testGeneratedBlockMatchesAChildSpan(string $side, string $display): void
    {
        $rule = 'display:'.$display.';width:60px; padding:2px;border:1px solid navy; text-align:right';
        $input = '<style>strong::'.$side.' {content:"Pack it well";'.$rule.'}</style>';
        $span = '<span style="'.$rule.'">Pack it well</span>';
        $text = $side === 'before' ? $span.'Code' : 'Code'.$span;
        $expected = '<p>Item <strong>'.$text.'</strong> here.</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($input.'<p>Item <strong>Code</strong> here.</p>')->output());
    }

    public function testEmptyStringRendersABorder(): void
    {
        $html = '<style>p:after {content:"";display:block;border-top:3px solid navy}</style><p>A</p><p>B</p>';
        $reference = '<p>A<span style="display:block;border-top:3px solid navy"></span></p>'
            .'<p>B<span style="display:block;border-top:3px solid navy"></span></p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        $this->assertPdfPages('', $html, ['AB']);
    }

    #[TestWith(['none'])]
    #[TestWith(['normal'])]
    #[TestWith(['attr(title raw-string)'])]
    public function testAbsentContentReservesNoSpaceAndDoesNotCount(string $content): void
    {
        $html = '<style>body {counter-reset:n} p:before {content:'.$content.';counter-increment:n;'
            .'display:block;min-height:32px;break-after:page} p:after {content:counter(n)}</style><p>A</p>';
        self::assertSame(Pdf::html('<p>A0</p>')->output(), Pdf::html($html)->output());
    }

    public function testPaginationIncludesGeneratedBlocksWithHiddenSiblings(): void
    {
        $style = '<style>@page {size:200px 120px;margin:12px} @page :left {height:80px}'
            .'p::after {content:"Next";display:block;break-before:page;break-inside:avoid}</style>';
        $html = $style.'<p>First</p>';
        $hidden = '<i hidden>Hidden</i>';
        $flow = Flow::read($html.$hidden, new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertNotNull($flow->withoutAvoidance());
        self::assertSame(Pdf::html($html)->output(), Pdf::html($html.$hidden)->output());
        $this->assertPdfPages('', $html.$hidden, ['First', 'Next']);
    }

    public function testGeneratedPrefixSelectsTheFirstPage(): void
    {
        $css = '@page {size:144px 96px;margin:12px} @page Label {size:168px 72px}'
            .'p::before {content:"Ship";display:block;page:Label}';
        $pdf = Pdf::html('<style>'.$css.'</style><p>Order</p>');
        self::assertEquals([new Paper(168, 72, 12), new Paper(144, 96, 12)], $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    public function testBlockPropertiesMatchTheWinningDisplayValue(): void
    {
        $css = 'p::before {width:60px;content:"A"} p::after {content:"B"}'
            .'p::before {display:block!important} p:before,p:after {display:inline} span {display:none}';
        $pdf = Pdf::html('<style>'.$css.'</style><p>Text</p>');
        self::assertSame(Pdf::html('<p>A<br>TextB</p>')->output(), $pdf->output());
    }

    public function testGeneratedSidesUseSeparateCounterValues(): void
    {
        $css = 'body {counter-reset:n} h2::before,h2::after {display:block;counter-increment:n;content:counter(n)}'
            .'h2 {bookmark-label:content(before) " " content() " " content(after)}';
        $body = '<h2>First</h2><h2>Second</h2>';
        $this->assertPdfPages($css, $body, ['1First23Second4']);
        $bytes = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertStringContainsString('/Title <'.bin2hex('1 First 2').'>', $bytes);
        self::assertStringContainsString('/Title <'.bin2hex('3 Second 4').'>', $bytes);
    }

    #[TestWith(['p::before {content:"A";width:20px} p::after {display:block}'])]
    #[TestWith(['p::after {display:block;border:1px solid} p::after {display:inline}'])]
    #[TestWith(['p::before {display:block;string-set:n content()}'])]
    #[TestWith(['p::before {display:block;bookmark-level:1}'])]
    #[TestWith(['p::marker {display:block}'])]
    public function testRejectsUnsupportedProperties(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>Text</p>');
    }
}
