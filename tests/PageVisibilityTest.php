<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageVisibilityTest extends TestCase
{
    #[TestWith(['hidden'])]
    #[TestWith(['COLLAPSE'])]
    #[TestWith(['var(--mask)'])]
    public function testDocumentContentAndBackgroundRemainVisibleAndHiddenPageBordersTakeUpSpace(string $value): void
    {
        $html = '<style>html {background:#00f8; --mask:hidden} body {background:yellow}'
            .'@page {size:320px 180px; margin:32px; padding:4px; marks:crop; border:6px solid transparent;'
            .'page-orientation:rotate-left} p + p {break-before:page}</style><p>North</p><p>South</p>';
        $hidden = str_replace('transparent', 'red; background:lime; outline:solid navy; visibility:'.$value, $html);
        $pdf = Pdf::html($hidden);
        self::assertCount(2, $pdf->papers);
        self::assertSame(42, $pdf->paper->printableLeftPx);
        self::assertSame(Pdf::html($html)->output(), $pdf->output());
        self::assertStringContainsString('<'.bin2hex('North').'> Tj', $pdf->output());
    }

    #[TestWith([''])]
    #[TestWith(['visibility:inherit'])]
    #[TestWith(['visibility:unset'])]
    #[TestWith(['visibility:visible; visibility:var(--missing)'])]
    #[TestWith(['visibility:visible; visibility:revert'])]
    public function testMarginBoxesInheritPageVisibility(string $rule): void
    {
        $html = '<style>@page {visibility:hidden; @top-left {content:"Draft"; background:lime; border:solid red;'
            .'outline:solid navy; text-decoration:underline wavy; font-family:Helvetica; z-index:-2; '.$rule.'}}</style>X';
        self::assertSame(Pdf::html('X')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['visible'])]
    #[TestWith(['initial'])]
    #[TestWith(['var(--show)'])]
    public function testVisibleMarginBoxesRetainTheirPaintAndStackingOrder(string $value): void
    {
        $html = '<style>body {background:yellow} @page {color:navy; @top-left {content:"Title";'
            .'background:lime; border:solid; outline:solid blue; z-index:-1} @bottom-center {content:counter(page)}}'
            .'</style>X';
        $css = '@page :first {--show:visible; visibility:hidden; @top-left {visibility:'.$value.'}'
            .'@bottom-center {visibility:'.$value.'}}';
        $visible = str_replace('</style>', $css.'</style>', $html);
        self::assertSame(Pdf::html($html)->output(), Pdf::html($visible)->output());
    }

    public function testHiddenMarginBoxesStillOccupySpaceBesideOtherMarginBoxes(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px;'
            .'@top-left {content:"Draft"; visibility:collapse; width:80px; background:red}'
            .'@top-center {content:""; background:navy}}</style>X';
        $flow = Flow::read($html, new Paper());
        $items = (new MarginLayout(null))->items($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1);
        self::assertEquals([new Rectangle('000080', 120, 0, 40, 40)], iterator_to_array($items));
    }

    #[TestWith(['width:1px'])]
    #[TestWith(['height:1px'])]
    public function testHiddenMarginBoxesMustStillFit(string $size): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fit');
        Pdf::html('<style>@page {@top-left {content:"Draft"; visibility:hidden; '.$size.'}}</style>X');
    }

    public function testHiddenPageNumbersDoNotSetPdfPageLabels(): void
    {
        $html = '<style>@page {@bottom-left {content:counter(page, upper-roman); visibility:hidden}}</style>X';
        self::assertSame(Pdf::html('X')->output(), Pdf::html($html)->output());
    }

    public function testRunningTitlesAndPageNumbersAdvanceAcrossHiddenMarginBoxes(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page { @top-center { content:string(chapter) }
                      @bottom-right { content:counter(page, lower-roman) "/" counter(pages) } }
              @page :first { visibility:hidden }
              @page :blank { visibility:collapse }
              h1 { string-set:chapter content() }
              p { break-before:right }
            </style>
            <h1>North</h1><p>South</p>
            HTML);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P () >> 2 << /S /r /St 3 >>]', $bytes);
        self::assertSame(2, substr_count($bytes, '/Type /Pagination'));
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $text);
        self::assertSame(array_map('bin2hex', ['North', 'South', 'North', 'iii/3']), $text[1]);
    }

    public function testPageVisibilityFollowsTheCascadeOnNamedAndBlankPages(): void
    {
        $html = '<style>@layer base { @page {visibility:hidden; @top-left {content:"Draft"}} }'
            .'@page {visibility:visible} @page :left {visibility:revert-layer}'
            .'@page :blank {visibility:inherit} @page Report {visibility:collapse !important}'
            .'@page Report:first {visibility:initial}</style>X';
        $flow = Flow::read($html, new Paper());
        foreach ([['', 0, true], ['', 1, false], [null, 1, true], ['Report', 0, false], ['', 2, true]] as [$name, $index, $visible]) {
            self::assertSame($visible, $flow->pageVisible($name, $index));
            self::assertSame($visible, $flow->marginsFor($name, $index)['boxes']['top-left']['visible']);
        }
    }

    public function testPageVisibilityDoesNotEnableVisibilityOnElements(): void
    {
        $html = '<style>@supports (visibility:hidden) {p {display:none}}</style><p>X</p>';
        self::assertSame(Pdf::html('<p>X</p>')->output(), Pdf::html($html)->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="visibility:hidden">X</p>');
    }

    #[TestWith(['@page {visibility:auto}'])]
    #[TestWith(['@page {visibility:hidden visible}'])]
    #[TestWith(['@page {@top-left {visibility:none}}'])]
    public function testInvalidVisibilityIsRejectedEvenInInactiveMedia(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style>X');
    }

    public function testHiddenPageNumbersDoNotOverrideVisiblePageNumberStyles(): void
    {
        $css = '@page {@top-left {content:counter(page, upper-roman)}'
            .'@bottom-left {visibility:hidden; content:counter(page, lower-alpha)}}';
        $bytes = Pdf::html('<style>'.$css.'</style>X')->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /R >>]', $bytes);
    }
}
