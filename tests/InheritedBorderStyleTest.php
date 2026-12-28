<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedBorderStyleTest extends TestCase
{
    #[TestWith(['border-style:inherit', 'solid double dotted dashed'])]
    #[TestWith(['border-style:INHERIT', 'solid double dotted dashed'])]
    #[TestWith(['border-inline-style:inherit', 'none double none dashed'])]
    #[TestWith(['border-block-style:inherit', 'solid none dotted'])]
    #[TestWith(['border-inline-start-style:inherit', 'none none none dashed'])]
    #[TestWith(['border-inline-end-style:inherit', 'none double none none'])]
    #[TestWith(['border-block-start-style:inherit', 'solid none none'])]
    #[TestWith(['border-block-end-style:inherit', 'none none dotted'])]
    #[TestWith(['border-left-style:inherit', 'none none none dashed'])]
    public function testEachBorderSideInheritsTheStyleOfTheCorrespondingParentSide(string $rule, string $expected): void
    {
        $html = '<style>section{border:6px navy;border-style:solid double dotted dashed}'
            .'p{border-width:3px;border-color:green;%s}</style><section><p>Orders</p></section>';
        $control = Pdf::html(sprintf($html, 'border-style:'.$expected))->output();
        self::assertNotSame(Pdf::html(sprintf($html, ''))->output(), $control);
        self::assertSame($control, Pdf::html(sprintf($html, $rule))->output());
    }

    public function testStylesAreInheritedOnlyFromTheImmediateParent(): void
    {
        $html = '<style>section{border:dashed;outline:solid}p{border-style:inherit;outline-style:inherit}</style>'
            .'<section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', 'none', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedBorderAndOutlineStylesHaveTheirInitialValuesOnTheRoot(): void
    {
        $html = '<style>html{border:5px solid;outline:dotted;border-style:inherit;outline-style:inherit}'
            .'body{border-style:inherit;outline-style:inherit}</style>A';
        self::assertSame(Pdf::html('A')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['border-style:inherit;border-left-style:solid', 'hidden double groove solid'])]
    #[TestWith(['border-top-style:solid!important;border-style:inherit', 'solid double groove dashed'])]
    #[TestWith(['border-inline-style:inherit;border-right-style:initial', 'none none none dashed'])]
    #[TestWith(['border:solid;border-block-end-style:inherit', 'solid solid groove solid'])]
    public function testTheCascadeResolvesEachBorderSideIndependently(string $css, string $expected): void
    {
        $html = '<style>section{border-style:hidden double groove dashed}p{%s}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(sprintf($html, 'border-style:'.$expected))->output(),
            Pdf::html(sprintf($html, $css))->output());
    }

    #[TestWith(['solid'])]
    #[TestWith(['double'])]
    #[TestWith(['dotted'])]
    #[TestWith(['auto'])]
    #[TestWith(['none'])]
    public function testTheChildKeepsItsOwnOutlineWidthAndColor(string $style): void
    {
        $html = '<style>section{outline:6px navy;outline-style:'.$style.'}p{margin:8px;outline:2px dashed green;'
            .'outline-style:inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', $style, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['p', '<p>A</p>', 'p{border:4px dashed navy}', 'dashed'])]
    #[TestWith(['hr', '<hr>', '', 'solid'])]
    public function testGeneratedBlocksInheritStylesFromTheirOriginatingElement(string $selector, string $body, string $css, string $expected): void
    {
        $html = '<style>'.$css.$selector.'::before{content:"X";display:block;border-width:1px;border-style:inherit}'
            .'</style>'.$body;
        $control = Pdf::html(str_replace('inherit', $expected, $html))->output();
        self::assertNotSame(Pdf::html(str_replace('inherit', 'none', $html))->output(), $control);
        self::assertSame($control, Pdf::html($html)->output());
    }

    public function testChildrenInheritStylesFromDetailsContent(): void
    {
        $html = '<style>details{border:4px dotted navy;outline:solid}'
            .'details::details-content,p{border-style:inherit;outline-style:inherit;margin:6px}</style>'
            .'<details open><summary>A</summary><p>B</p></details>';
        $control = str_replace(['border-style:inherit', 'outline-style:inherit'],
            ['border-style:dotted', 'outline-style:solid'], $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['solid', 'Cover'])]
    #[TestWith(['hidden', 'Note'])]
    #[TestWith(['none', 'Note'])]
    public function testInheritedBordersAffectPageSelection(string $style, string $page): void
    {
        $html = '<style>body{border-top-style:'.$style.';border-width:0}div{page:Cover;border-top-style:inherit}'
            .'p{page:Note}</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
    }

    #[TestWith(['inherit'])]
    #[TestWith(['var(--style, inherit)'])]
    public function testAnInheritedPageBorderChangesThePrintableArea(string $value): void
    {
        $html = '<style>html{border-style:none dashed;border-width:0}body{border-style:dotted}'
            .'@page{size:200px 120px;margin:10px;border-width:5px}@page :left{border-style:'.$value.'}'
            .'p+p{break-before:page}</style><p>A</p><p>B</p><p>C</p>';
        $flow = Flow::read($html, new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertSame(['none', 'dashed', 'none', 'dashed'], $flow->pageBorderStylesFor('', 1));
        $pdf = Pdf::html($html);
        self::assertSame([180, 170, 180], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame(Pdf::html(str_replace($value, 'none dashed', $html))->output(), $pdf->output());
    }

    public function testPageMarginBoxesInheritStylesFromTheSelectedPage(): void
    {
        $html = '<style>html{border-style:solid none;outline-style:dashed}'
            .'@page{size:320px 200px;margin:40px;border-style:inherit;outline-style:inherit;'
            .'@top-left{content:"Orders";border-width:2px;border-style:inherit;outline-style:inherit}}'
            .'@page :left{border-style:none dotted;outline-style:solid}p+p{break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        foreach ([[0, [2, 0, 2, 0], 'dashed'], [1, [0, 2, 0, 2], 'solid']] as [$index, $widths, $outline]) {
            $header = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame($flow->pageBorderStylesFor('', $index), $header['border-style']);
            self::assertSame($widths, $header['border-width']);
            self::assertSame($outline, $flow->pageOutlineFor('', $index)[3]);
            self::assertSame($outline, $header['outline'][3]);
        }
        self::assertCount(2, Pdf::html($html)->papers);
    }

    public function testAnInheritedMarginBoxStyleUsesThePaperDefault(): void
    {
        $html = '<style>@page{@top-left{content:"A";border-style:inherit} @top-right{content:"B"}}</style>X';
        $flow = Flow::read($html, new Paper(320, 200, 40, borderTopPx: 2));
        $boxes = $flow->marginsFor('', 0)['boxes'];
        self::assertSame([3, 3, 3, 3], $boxes['top-left']['border-width']);
        self::assertSame([0, 0, 0, 0], $boxes['top-right']['border-width']);
    }

    #[TestWith(['p{border-style:inherit solid}'])]
    #[TestWith(['p{border-block-style:solid inherit}'])]
    #[TestWith(['p{border-north-style:inherit}'])]
    #[TestWith(['p { border: inherit red }'])]
    #[TestWith(['p { outline: auto inherit }'])]
    #[TestWith(['p{outline-style:inherit auto}'])]
    #[TestWith(['span{border-style:inherit}'])]
    #[TestWith(['p::before{outline-style:inherit}'])]
    #[TestWith(['@page{border-inline-style:inherit none}'])]
    #[TestWith(['@page{@top-left{outline-style:hidden}}'])]
    public function testPropertyAndValueChecksApplyToInheritedStyles(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><span>A</span></p>');
    }

    public function testInheritedBordersAffectPageBreaks(): void
    {
        $html = '<style>@page{size:140px 60px;margin:0}body{border-style:solid none;border-width:0}'
            .'p{border-style:inherit;border-width:2px}</style><p>A</p><p>B</p><p>C</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html(str_replace('inherit', 'solid none', $html))->output(), $pdf->output());
    }

    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['revert'])]
    public function testAnInheritedStyleCanBeReset(string $keyword): void
    {
        $html = '<style>body{border:solid;outline:dotted}p{border-style:inherit;outline-style:inherit;'
            .'border-style:'.$keyword.';outline-style:'.$keyword.'}</style><p>A</p>';
        self::assertSame(Pdf::html(str_replace('inherit', 'none', $html))->output(), Pdf::html($html)->output());
    }

    public function testStyleInheritanceWithVariableFallbacksAndFeatureQueries(): void
    {
        $html = '<style>section{border:4px dashed navy}p{border-width:1px;border-color:green}'
            .'@supports (border-style:inherit) and (outline-style:inherit){p{border-style:var(--line, inherit)}}'
            .'</style><section><p>Orders</p></section>';
        $control = '<style>section{border:4px dashed navy}section > p{border:1px dashed green}</style>'
            .'<section><p>Orders</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }
}
