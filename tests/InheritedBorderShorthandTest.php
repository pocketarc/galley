<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedBorderShorthandTest extends TestCase
{
    private const string SIDES = 'border-top:1px solid red;border-right:2px dotted green;'
        .'border-bottom:3px double blue;border-left:4px dashed navy';

    #[TestWith(['border', self::SIDES])]
    #[TestWith(['border-top', 'border-top:1px solid red'])]
    #[TestWith(['border-right', 'border-right:2px dotted green'])]
    #[TestWith(['border-bottom', 'border-bottom:3px double blue'])]
    #[TestWith(['border-left', 'border-left:4px dashed navy'])]
    #[TestWith(['border-block', 'border-top:1px solid red;border-bottom:3px double blue'])]
    #[TestWith(['border-inline', 'border-left:4px dashed navy;border-right:2px dotted green'])]
    #[TestWith(['border-inline-start', 'border-left:4px dashed navy'])]
    #[TestWith(['border-inline-end', 'border-right:2px dotted green'])]
    #[TestWith(['border-block-start', 'border-top:1px solid red'])]
    #[TestWith(['border-block-end', 'border-bottom:3px double blue'])]
    public function testEachShorthandInheritsTheMatchingSides(string $name, string $expected): void
    {
        $html = '<style>section{'.self::SIDES.'}p{border:5px solid teal;%s}</style><section><p>Orders</p></section>';
        $control = Pdf::html(sprintf($html, $expected))->output();
        self::assertNotSame(Pdf::html(sprintf($html, ''))->output(), $control);
        self::assertSame($control, Pdf::html(sprintf($html, $name.':INHERIT'))->output());
    }

    #[TestWith(['border:inherit;border-bottom-style:solid', 'border:2px dashed navy;border-bottom-style:solid'])]
    #[TestWith(['border-color:red!important;border:inherit', 'border:2px dashed red'])]
    #[TestWith(['border:inherit!important;border-width:4px', 'border:2px dashed navy'])]
    #[TestWith(['border-inline:inherit;border-left:unset', 'border-right:2px dashed navy'])]
    #[TestWith(['border:inherit;border:initial', 'border:none'])]
    #[TestWith(['border:inherit;border:revert', 'border:none'])]
    #[TestWith(['outline-width:1px!important;outline:inherit', 'outline:1px dotted red'])]
    public function testEachComponentCascadesIndependently(string $rule, string $expected): void
    {
        $html = '<style>section{border:2px dashed navy;outline:4px dotted red}p{margin:6px;%s}</style>'
            .'<section><p>Orders</p></section>';
        self::assertSame(Pdf::html(sprintf($html, $expected))->output(), Pdf::html(sprintf($html, $rule))->output());
    }

    #[TestWith(['inset'])]
    #[TestWith(['-1px'])]
    #[TestWith(['3px'])]
    public function testOutlineInheritancePreservesTheChildsOffset(string $offset): void
    {
        $html = '<style>section{outline:4px dotted red;outline-offset:6px}'
            .'p{margin:10px;outline-offset:'.$offset.';outline:inherit}</style><section><p>A</p></section>';
        $control = str_replace('inherit', '4px dotted red', $html);
        self::assertNotSame(Pdf::html(str_replace($offset, '6px', $control))->output(), Pdf::html($control)->output());
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testInheritedLinesUseTheParentsFontAndTheChildsTextColor(): void
    {
        $html = '<style>section{color:red;font-size:20px;border:.2em solid;outline:.2em solid currentColor}'
            .'p{margin:10px;font-size:12px;color:navy;border:inherit;outline:inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '4px solid navy', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function testGeneratedBlocksInheritBordersAndOutlines(string $side): void
    {
        $html = '<style>p{border:3px solid #1238;outline:2px dashed navy}'
            .'p::'.$side.'{content:"A";display:block;margin:5px;border:inherit;outline:inherit}</style><p>B</p>';
        $control = str_replace('border:inherit;outline:inherit', 'border:3px solid #1238;outline:2px dashed navy', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testInheritedShorthandsOnTheRootUseInitialValues(): void
    {
        $html = '<style>html{border:5px dashed navy;outline:4px dotted red;border:inherit;outline:inherit;'
            .'color:green;border-top-style:solid;outline-style:solid}</style>A';
        $control = '<style>html{color:green;border-top:3px solid green;outline:3px solid green}</style>A';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testInheritedShorthandsAffectPageBreaks(): void
    {
        $html = '<style>@page{size:140px 65px;margin:0}body{border-block:2px solid navy}'
            .'p{border-block:inherit}</style><p>A</p><p>B</p><p>C</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html(str_replace('inherit', '2px solid navy', $html))->output(), $pdf->output());
    }

    public function testPagesAndMarginBoxesInheritEachSideIndependently(): void
    {
        $html = '<style>html{'.self::SIDES.';outline:2px solid teal;outline-offset:4px}'
            .'@page{size:300px 200px;margin:40px;border:inherit;outline:inherit;outline-offset:1px;'
            .'@top-left{content:"A";border:inherit;outline:inherit}}'
            .'@page :left{border-inline:5px solid red;outline:auto}p+p{break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertSame([214, 210], array_column(Pdf::html($html)->papers, 'printableWidthPx'));
        foreach ([0, 1] as $index) {
            $header = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame($index === 0 ? [1, 2, 3, 4] : [1, 5, 3, 5], $header['border-width']);
            self::assertSame($flow->pageBorderColorsFor('', $index), $header['border-color']);
            self::assertSame($flow->pageBorderStylesFor('', $index), $header['border-style']);
            self::assertSame(1, $flow->pageOutlineFor('', $index)[2]);
            self::assertSame($index === 0 ? ['008080', 2, 0, 'solid'] : ['b3d7ff', 3, 0, 'auto'], $header['outline']);
        }
    }

    public function testShorthandsCanInheritThroughVariableFallbacksAndFeatureQueries(): void
    {
        $html = '<style>section{border:2px solid navy;outline:2px solid navy}'
            .'@supports (border:inherit) and (border-inline:inherit) and (outline:inherit){'
            .'p{border:var(--edge,inherit);outline:var(--line,inherit)}}</style><section><p>A</p></section>';
        $control = '<style>section,p{border:2px solid navy;outline:2px solid navy}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['p{border:solid inherit}'])]
    #[TestWith(['p{border-inline:inherit 2px}'])]
    #[TestWith(['p{border-bottom:inherit inherit}'])]
    #[TestWith(['p{border-north:inherit}'])]
    #[TestWith(['p{border-image:inherit}'])]
    #[TestWith(['p{outline:inherit blue}'])]
    #[TestWith(['span{border:inherit}'])]
    #[TestWith(['p::after{outline:inherit}'])]
    #[TestWith(['@page{border-block:inherit red}'])]
    #[TestWith(['@page{@top-left{outline:inherit dotted}}'])]
    public function testInvalidCombinationsAndUnsupportedPropertiesAreRejected(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><span>A</span></p>');
    }

    public function testChildrenInheritBordersFromTheirImmediateParent(): void
    {
        $html = '<style>section{border:solid;outline:dashed}p{border:inherit;outline:inherit}</style>'
            .'<section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', 'none', $html))->output(), Pdf::html($html)->output());
    }

    public function testChildrenCanOverrideAnInheritedAutomaticOutline(): void
    {
        $html = '<style>section{outline:7px auto}p{margin:10px;outline:inherit;outline-style:dashed}</style>'
            .'<section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '7px dashed #b3d7ff', $html))->output(), Pdf::html($html)->output());
    }

    public function testMarginBoxesInheritPaperBorders(): void
    {
        $paper = new Paper(300, 200, 40, borderTopPx: 2, borderLeftPx: 5);
        $html = '<style>@page{@top-left{content:"A";color:navy;border:inherit}}</style>X';
        $header = Flow::read($html, $paper)->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame([2, 0, 0, 5], $header['border-width']);
        self::assertSame(array_fill(0, 4, 'solid'), $header['border-style']);
        self::assertSame(array_fill(0, 4, '000080'), $header['border-color']);
    }

    public function testInheritedShorthandsFollowDisclosureContentStyles(): void
    {
        $html = '<style>details{border:1px solid red}details::details-content{border:2px dashed navy;outline:3px solid teal}'
            .'p{border:inherit;outline:inherit}</style><details open><summary>A</summary><p>B</p></details>';
        $control = str_replace('border:inherit;outline:inherit', 'border:2px dashed navy;outline:3px solid teal', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }
}
