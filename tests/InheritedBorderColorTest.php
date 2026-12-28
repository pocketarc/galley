<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedBorderColorTest extends TestCase
{
    private const string MIX = 'color-mix(in srgb, currentColor calc(50% + 10% * sign(1em - 10px)), blue)';

    #[TestWith(['border-color:inherit', 'red green blue navy'])]
    #[TestWith(['border-color:INHERIT', 'red green blue navy'])]
    #[TestWith(['border-inline-color:inherit', 'black green black navy'])]
    #[TestWith(['border-block-color:inherit', 'red black blue'])]
    #[TestWith(['border-inline-start-color:inherit', 'black black black navy'])]
    #[TestWith(['border-inline-end-color:inherit', 'black green black black'])]
    #[TestWith(['border-block-start-color:inherit', 'red black black'])]
    #[TestWith(['border-block-end-color:inherit', 'black black blue'])]
    #[TestWith(['border-left-color:inherit', 'black black black navy'])]
    #[TestWith(['border-top-color:inherit', 'red black black'])]
    #[TestWith(['border-right-color:inherit', 'black green black black'])]
    #[TestWith(['border-bottom-color:inherit', 'black black blue'])]
    public function testEachSideInheritsTheColorOfTheSameSideOnTheParent(string $rule, string $expected): void
    {
        $html = '<style>section{border-color:red green blue navy}p{border:1px solid black;%s}</style>'
            .'<section><p>Orders</p></section>';
        $control = Pdf::html(sprintf($html, 'border-color:'.$expected))->output();
        self::assertNotSame(Pdf::html(sprintf($html, ''))->output(), $control);
        self::assertSame($control, Pdf::html(sprintf($html, $rule))->output());
    }

    #[TestWith(['currentColor', 'lime'])]
    #[TestWith(['contrast-color(currentColor)', 'black'])]
    #[TestWith(['color-mix(in srgb, currentColor, blue)', '#008080'])]
    public function testInheritedCurrentColorUsesTheChildTextColor(string $color, string $expected): void
    {
        $html = '<style>section{color:navy;border-color:'.$color.';outline-color:'.$color.'}'
            .'p{color:lime;border:solid;outline:dashed;border-color:inherit;outline-color:inherit}</style>'
            .'<section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', $expected, $html))->output(), Pdf::html($html)->output());
    }

    public function testColorsAreInheritedOnlyFromTheImmediateParent(): void
    {
        $html = '<style>section{border-color:red;outline-color:blue}'
            .'p{color:green;border:solid;outline:auto;border-color:inherit;outline-color:inherit}</style>'
            .'<section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', 'green', $html))->output(), Pdf::html($html)->output());
    }

    public function testChildWidthsAndStylesStayTheSameWhenColorsAreInherited(): void
    {
        $html = '<style>div{border:6px double #1238;outline:4px dashed navy}'
            .'p{margin:6px;border:1px solid;outline:2px dotted;border-color:inherit;outline-color:inherit}</style>'
            .'<div><p>A</p></div>';
        $control = str_replace('border-color:inherit;outline-color:inherit', 'border-color:#1238;outline-color:navy', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function testGeneratedBlocksInheritColorsFromTheirOriginatingElement(string $side): void
    {
        $html = '<style>p{font-size:9px;border-color:'.self::MIX.';outline-color:'.self::MIX.'}'
            .'p::'.$side.'{display:block;content:"X";font-size:11px;color:red;border:solid;outline:dotted;'
            .'border-color:inherit;outline-color:inherit}</style><p>A</p>';
        self::assertSame(Pdf::html(str_replace('inherit', '#609', $html))->output(), Pdf::html($html)->output());
    }

    public function testFontRelativeColorsUseTheParentFontSizeAndChildTextColor(): void
    {
        $html = '<style>section{color:green;font-size:9px;border-color:'.self::MIX.';outline-color:'.self::MIX.'}'
            .'div,p{font-size:11px;border:solid;outline:dotted;border-color:inherit;outline-color:inherit}'
            .'div{color:red}p{color:lime}</style><section><div><p>A</p></div><p>B</p></section>';
        $control = str_replace('inherit', 'color-mix(in srgb, currentColor 40%, blue)', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testFontSizesForRootAndPageColors(): void
    {
        $html = '<style>html{font-size:9px;border-color:'.self::MIX.';outline-color:'.self::MIX.'}'
            .'@page{font-size:11px;color:red;border:solid;outline:solid;border-color:inherit;outline-color:inherit;'
            .'border-right-color:'.self::MIX.';@top-left{content:"A";font-size:9px;color:lime;'
            .'border:solid;outline:solid;border-color:inherit;outline-color:inherit}} </style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame(['660099', '990066', '660099', '660099'], $flow->pageBorderColorsFor('', 0));
        self::assertSame('660099', $flow->pageOutlineFor('', 0)[0]);
        $header = $flow->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame(['006699', '009966', '006699', '006699'], $header['border-color']);
        self::assertSame('006699', $header['outline'][0]);
    }

    public function testMarginBoxesInheritColorsFromTheSelectedPage(): void
    {
        $html = '<style>html{border-color:navy;outline:auto}body{border-color:green;outline-color:green}'
            .'@page{border:solid;outline:solid;border-color:inherit;outline-color:inherit;'
            .'@top-left{content:"Orders";border:solid;outline:auto;border-color:inherit;outline-color:inherit}}'
            .'@page :left{border-color:red blue;outline-color:teal}p+p{break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        foreach ([[0, ['000080', '000080'], 'b3d7ff'], [1, ['ff0000', '0000ff'], '008080']] as [$index, $pair, $color]) {
            $header = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame([...$pair, ...$pair], $flow->pageBorderColorsFor('', $index));
            self::assertSame([...$pair, ...$pair], $header['border-color']);
            self::assertSame($color, $flow->pageOutlineFor('', $index)[0]);
            self::assertSame($color, $header['outline'][0]);
        }
        self::assertCount(2, Pdf::html($html)->papers);
    }

    #[TestWith(['auto', 'solid', '#b3d7ff'])]
    #[TestWith(['auto currentColor', 'solid', 'red'])]
    #[TestWith(['solid', 'auto', 'red'])]
    #[TestWith(['none', 'auto', 'red'])]
    #[TestWith(['auto navy', 'dashed', 'navy'])]
    public function testInheritedAutoOutlineColorDependsOnTheParentOutlineStyle(string $parent, string $child, string $expected): void
    {
        $html = '<style>section{color:green;outline:'.$parent.'}p{margin:6px;color:red;outline:'.$child.';'
            .'outline-color:inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', $expected, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['border-color:inherit;border-left-color:teal', 'red green blue teal'])]
    #[TestWith(['border-top-color:teal!important;border-color:inherit', 'teal green blue navy'])]
    #[TestWith(['border-inline-color:inherit;border-right-color:initial', 'black black black navy'])]
    #[TestWith(['border-color:inherit;border-block:solid', 'black green black navy'])]
    public function testEachColorCascadesIndependently(string $rule, string $expected): void
    {
        $html = '<style>section{border-color:red green blue navy}p{border:solid;%s}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(sprintf($html, 'border-color:'.$expected))->output(),
            Pdf::html(sprintf($html, $rule))->output());
    }

    public function testTransparentBordersStillTakeUpSpace(): void
    {
        $html = '<style>section{border-color:transparent;outline-color:transparent}'
            .'p{border:4px solid;outline:dashed;border-color:inherit;outline-color:inherit}</style><section><p>A</p></section>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(Pdf::html(str_replace('inherit', 'transparent', $html))->output(), $pdf);
        self::assertNotSame(Pdf::html('<section><p>A</p></section>')->output(), $pdf);
    }

    #[TestWith(['p{border-color:inherit red}'])]
    #[TestWith(['p{border-inline-color:blue inherit}'])]
    #[TestWith(['p{border-north-color:inherit}'])]
    #[TestWith(['p{border:solid inherit}'])]
    #[TestWith(['p{outline-color:inherit auto}'])]
    #[TestWith(['span{border-color:inherit}'])]
    #[TestWith(['p::after{outline-color:inherit}'])]
    #[TestWith(['@page{border-block-color:inherit red}'])]
    #[TestWith(['@page{@top-left{outline-color:blue inherit}}'])]
    public function testPropertyAndValueValidationForInheritedColors(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><span>A</span></p>');
    }

    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['revert'])]
    public function testDefaultRootColorsAndExplicitResets(string $keyword): void
    {
        $html = '<style>html{color:navy;border:solid red;outline:auto red;border-color:inherit;outline-color:inherit}'
            .'body{color:green;border:solid;outline:auto;border-color:inherit;outline-color:inherit;'
            .'border-color:'.$keyword.';outline-color:'.$keyword.'}</style>A';
        $control = '<style>html{color:navy;border:solid;outline:auto}body{color:green;border:solid;outline:auto}</style>A';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testVariableFallbacksAndFeatureQueries(): void
    {
        $html = '<style>section{border-color:navy;outline-color:red}p{border:solid;outline:dashed}'
            .'@supports (border-color:inherit) and (outline-color:inherit){p{border-color:var(--edge, inherit);'
            .'outline-color:var(--line, inherit)}}</style><section><p>Orders</p></section>';
        $control = '<style>section > p{border:solid navy;outline:dashed red}</style><section><p>Orders</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testChildrenInheritColorsFromDisclosureContent(): void
    {
        $html = '<style>details{border-color:blue;outline-color:blue}'
            .'details::details-content{border-color:navy;outline-color:navy}'
            .'p{border:solid;outline:dashed;border-color:inherit;outline-color:inherit}</style>'
            .'<details open><summary>A</summary><p>B</p></details>';
        self::assertSame(Pdf::html(str_replace('inherit', 'navy', $html))->output(), Pdf::html($html)->output());
    }
}
