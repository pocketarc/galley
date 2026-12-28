<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedBorderWidthTest extends TestCase
{
    #[TestWith(['border-width', '1px 2px 3px 4px'])]
    #[TestWith(['border-top-width', '1px 5px 5px'])]
    #[TestWith(['border-right-width', '5px 2px 5px 5px'])]
    #[TestWith(['border-bottom-width', '5px 5px 3px'])]
    #[TestWith(['border-left-width', '5px 5px 5px 4px'])]
    #[TestWith(['border-block-width', '1px 5px 3px'])]
    #[TestWith(['border-inline-width', '5px 2px 5px 4px'])]
    #[TestWith(['border-block-start-width', '1px 5px 5px'])]
    #[TestWith(['border-block-end-width', '5px 5px 3px'])]
    #[TestWith(['border-inline-start-width', '5px 5px 5px 4px'])]
    #[TestWith(['border-inline-end-width', '5px 2px 5px 5px'])]
    public function testEachBorderInheritsTheParentWidthOnTheSameSide(string $name, string $expected): void
    {
        $html = '<style>section{border-width:thin 2px medium 4px}p{border:thick solid navy;%s}</style>'
            .'<section><p>Orders</p></section>';
        $control = Pdf::html(sprintf($html, 'border-width:'.$expected))->output();
        self::assertNotSame(Pdf::html(sprintf($html, ''))->output(), $control);
        self::assertSame($control, Pdf::html(sprintf($html, $name.':InHeRiT'))->output());
    }

    #[TestWith(['.2em', 4])]
    #[TestWith(['.25lh', 6])]
    #[TestWith(['.5ch', 6])]
    #[TestWith(['.25rem', 4])]
    #[TestWith(['min(.2em, 6px)', 4])]
    #[TestWith(['clamp(1px, .25lh, 8px)', 6])]
    #[TestWith(['calc(.2em + .9px)', 4])]
    #[TestWith(['calc(.2em - 3.9px)', 1])]
    #[TestWith(['calc(.2em - 6px)', 0])]
    public function testInheritedWidthsUseTheParentFontAndLineHeight(string $length, int $width): void
    {
        $html = '<style>html{font-size:16px}section{font-size:20px;line-height:24px;border-width:'.$length.';'
            .'outline-width:'.$length.'}p{font-size:12px;line-height:16px;border:solid;outline:dotted;'
            .'border-width:inherit;outline-width:inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', $width.'px', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedWidthsStayTheSameAcrossSeveralFontChanges(): void
    {
        $html = '<style>section{font-size:20px;border-width:.25em;outline-width:.25em}'
            .'div{font-size:12px}p{font-size:8px}div,p{border:solid;outline:dashed;border-width:inherit;'
            .'outline-width:inherit}</style><section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '5px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['none'])]
    #[TestWith(['hidden'])]
    public function testChildCanDisplayABorderWhenTheParentHasNoVisibleBorder(string $style): void
    {
        $html = '<style>section{border:6px '.$style.' red}p{border:solid navy;border-width:inherit}</style>'
            .'<section><p>A</p></section>';
        $control = '<section><p style="border:6px solid navy">A</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['auto', 'dotted', 7])]
    #[TestWith(['none', 'solid', 7])]
    #[TestWith(['solid', 'auto', 3])]
    public function testGalleyIgnoresWidthOnlyWhenPaintingAutomaticOutlines(string $parent, string $child, int $expected): void
    {
        $html = '<style>section{outline:7px '.$parent.'}p{margin:10px;outline:'.$child.' navy;'
            .'outline-width:inherit;outline-offset:inset}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', $expected.'px', $html))->output(), Pdf::html($html)->output());
    }

    public function testWidthsUseTheFirstPrintableAreaAndTheParentFont(): void
    {
        $html = '<style>@page{size:220px 160px;margin:10px}section{font-size:20px;'
            .'border-width:calc(.2em + 1vw);outline-width:calc(.2em + 1vw)}'
            .'p{font-size:10px;border:solid;outline:dashed;border-width:inherit;outline-width:inherit}</style>'
            .'<section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '6px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(.2em - 3px)', 'Cover'])]
    #[TestWith(['calc(.2em - 4px)', 'Note'])]
    #[TestWith(['calc(3vw - .2em)', 'Cover'])]
    #[TestWith(['calc(2vw - .2em)', 'Note'])]
    public function testInheritedWidthsCanAffectFirstPageSelection(string $width, string $page): void
    {
        $html = '<style>@page{size:220px 160px;margin:10px}body{font-size:20px;border-top-width:'.$width.'}'
            .'div{font-size:10px;page:Cover;border-top:solid;border-top-width:inherit}p{page:Note}</style>'
            .'<div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function testGeneratedBlocksInheritWidthsFromTheirOriginatingElement(string $side): void
    {
        $html = '<style>p{font-size:20px;border-width:.25em;outline-width:.25em}'
            .'p::'.$side.'{display:block;content:"A";font-size:12px;border:solid;outline:dotted;'
            .'border-width:inherit;outline-width:inherit}</style><p>B</p>';
        self::assertSame(Pdf::html(str_replace('inherit', '5px', $html))->output(), Pdf::html($html)->output());
    }

    public function testChildrenInheritWidthsFromDisclosureContent(): void
    {
        $html = '<style>details{border-width:7px}details::details-content{font-size:20px;border-width:.25em}'
            .'p{font-size:8px;border:solid;border-width:inherit}</style><details open><summary>A</summary><p>B</p></details>';
        self::assertSame(Pdf::html(str_replace('inherit', '5px', $html))->output(), Pdf::html($html)->output());
    }

    public function testPageBordersUseTheRootFontAndMarginBoxesUseThePageFont(): void
    {
        $html = '<style>html{font-size:20px;border-width:.25em;outline-width:.25em}'
            .'body{border-width:7px}@page{font-size:16px;border:solid;outline:dotted;'
            .'border-width:inherit;border-inline-width:.25em;outline-width:inherit;'
            .'@top-left{content:"A";font-size:12px;border:solid;outline:dashed;'
            .'border-width:inherit;outline-width:inherit}}</style>X';
        $flow = Flow::read($html, new Paper());
        $header = $flow->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame(5, $flow->paperFor('', 0)->borderTopPx);
        self::assertSame(4, $flow->paperFor('', 0)->borderRightPx);
        self::assertSame(5, $flow->pageOutlineFor('', 0)[1]);
        self::assertSame([5, 4, 5, 4], $header['border-width']);
        self::assertSame(5, $header['outline'][1]);
    }

    public function testMarginBoxesInheritPaperDefaults(): void
    {
        $paper = new Paper(300, 200, 40, borderTopPx: 1, borderRightPx: 4, borderLeftPx: 6);
        $html = '<style>@page{border-top-style:none;@top-left{content:"A";border:solid;border-width:inherit}}</style>X';
        $flow = Flow::read($html, $paper);
        self::assertSame(0, $flow->paperFor('', 0)->borderTopPx);
        self::assertSame([1, 4, 0, 6], $flow->marginsFor('', 0)['boxes']['top-left']['border-width']);
    }

    public function testRootDefaultsOverridePaperWidthsOnThePage(): void
    {
        $paper = new Paper(300, 200, 40, borderTopPx: 1, borderRightPx: 4, borderLeftPx: 6);
        $html = '<style>html{border-width:inherit;outline-width:inherit}'
            .'@page{border-width:inherit;outline:solid;outline-width:inherit}</style>X';
        $flow = Flow::read($html, $paper);
        self::assertSame(214, $flow->paperFor('', 0)->printableWidthPx);
        self::assertSame(114, $flow->paperFor('', 0)->printableHeightPx);
        self::assertSame(3, $flow->pageOutlineFor('', 0)[1]);
    }

    public function testInheritedWidthsAffectPagination(): void
    {
        $html = '<style>@page{size:140px 60px;margin:0}body{border-width:2px}p{border-style:solid none;'
            .'border-width:inherit}</style><p>A</p><p>B</p><p>C</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html(str_replace('inherit', '2px', $html))->output(), $pdf->output());
    }

    #[TestWith(['p{border-width:inherit thin}'])]
    #[TestWith(['p{border-block-width:1px inherit}'])]
    #[TestWith(['p{border-north-width:inherit}'])]
    #[TestWith(['p{outline-width:inherit 2px}'])]
    #[TestWith(['p{outline:dotted inherit}'])]
    #[TestWith(['span{border-width:inherit}'])]
    #[TestWith(['p::before{outline-width:inherit}'])]
    #[TestWith(['@page{border-inline-width:inherit thick}'])]
    #[TestWith(['@page{@top-left{outline-width:2px inherit}}'])]
    public function testGalleyRejectsInvalidInheritedWidths(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><span>A</span></p>');
    }

    #[TestWith(['border-top-width', '1vw'])]
    #[TestWith(['outline-width', 'calc(.2em + 1vh)'])]
    public function testPagesCannotInheritViewportRelativeWidths(string $name, string $length): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pages cannot inherit dimensions, margins, padding, border widths, outline widths or outline offsets expressed in viewport units. Use an absolute or font-relative length instead.');
        Pdf::html('<style>html{'.$name.':'.$length.'}@page{border:solid;outline:solid;'.$name.':inherit}</style>X');
    }

    #[TestWith(['border-width:inherit;border-inline-end-width:initial', '1px 3px 4px 5px'])]
    #[TestWith(['border-top-width:6px!important;border-width:inherit', '6px 2px 4px 5px'])]
    #[TestWith(['border-inline-width:inherit;border-left-width:unset', '3px 2px 3px 3px'])]
    #[TestWith(['border-width:inherit;border-block:solid', '3px 2px 3px 5px'])]
    public function testWidthInheritanceFollowsTheCascade(string $rule, string $expected): void
    {
        $html = '<style>section{border-width:1px 2px 4px 5px}p{border:solid;%s}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(sprintf($html, 'border-width:'.$expected))->output(),
            Pdf::html(sprintf($html, $rule))->output());
    }

    public function testWidthInheritanceWithVariableFallbacksAndFeatureQueries(): void
    {
        $html = '<style>section{border-width:1px;outline-width:4px}p{border:solid;outline:dashed}'
            .'@supports (border-width:inherit) and (outline-width:inherit){p{border-width:var(--edge, inherit);'
            .'outline-width:var(--line, inherit)}}</style><section><p>Orders</p></section>';
        $control = '<style>section > p{border:1px solid;outline:4px dashed}</style><section><p>Orders</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testChildrenCanInheritTheDefaultWidthOfHorizontalRules(): void
    {
        $html = '<style>hr::before{content:"X";display:block;border:solid;border-width:inherit}</style><hr>';
        self::assertSame(Pdf::html(str_replace('inherit', '1px', $html))->output(), Pdf::html($html)->output());
    }

    public function testWidthInheritanceStopsAtTheImmediateParent(): void
    {
        $html = '<style>section{border-width:8px;outline-width:8px}p{border:1px solid;outline:1px dotted;'
            .'border-width:inherit;outline-width:inherit}</style><section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', 'medium', $html))->output(), Pdf::html($html)->output());
    }

    public function testMarginBoxesInheritWidthsFromTheSelectedPage(): void
    {
        $html = '<style>html{border-width:5px}@page{size:320px 200px;margin:40px;border:1px solid;'
            .'@top-left{content:"A";border:solid;border-width:inherit}}@page :left{border-width:inherit}'
            .'p+p{break-before:page}</style><p>A</p><p>B</p><p>C</p>';
        $flow = Flow::read($html, new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertSame([238, 230, 238], array_column(Pdf::html($html)->papers, 'printableWidthPx'));
        foreach ([1, 5, 1] as $index => $width) {
            self::assertSame(array_fill(0, 4, $width), $flow->marginsFor('', $index)['boxes']['top-left']['border-width']);
        }
    }
}
