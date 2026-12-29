<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedSpacingTest extends TestCase
{
    #[TestWith(['', '1px 2px 3px 4px'])]
    #[TestWith(['-top', '1px 5px 5px'])]
    #[TestWith(['-right', '5px 2px 5px 5px'])]
    #[TestWith(['-bottom', '5px 5px 3px'])]
    #[TestWith(['-left', '5px 5px 5px 4px'])]
    #[TestWith(['-block', '1px 5px 3px'])]
    #[TestWith(['-inline', '5px 2px 5px 4px'])]
    #[TestWith(['-block-start', '1px 5px 5px'])]
    #[TestWith(['-block-end', '5px 5px 3px'])]
    #[TestWith(['-inline-start', '5px 5px 5px 4px'])]
    #[TestWith(['-inline-end', '5px 2px 5px 5px'])]
    public function testEachSideInheritsTheMatchingMarginOrPadding(string $side, string $expected): void
    {
        foreach (['margin', 'padding'] as $property) {
            $html = '<style>section{border:solid;'.$property.':1px 2px 3px 4px}p{background:navy content-box;'
                .$property.':5px;%s}</style><section><p>Orders</p></section>';
            $control = Pdf::html(sprintf($html, $property.':'.$expected))->output();
            self::assertNotSame(Pdf::html(sprintf($html, ''))->output(), $control);
            self::assertSame($control, Pdf::html(sprintf($html, $property.$side.':InHeRiT'))->output());
        }
    }

    #[TestWith(['padding-inline'])]
    #[TestWith(['padding-block'])]
    #[TestWith(['margin-inline'])]
    #[TestWith(['margin-block'])]
    public function testInheritedPercentagesUseTheChildsContainingBlock(string $property): void
    {
        $html = '<style>section{width:200px;border:solid;'.$property.':10%}p{'.$property.':inherit}</style>'
            .'<section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '20px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(10% + .5em)', '30px', '20px'])]
    #[TestWith(['min(.75em, 10%)', '15px', '10px'])]
    #[TestWith(['clamp(0px, 10%, .5lh)', '12px', '10px'])]
    #[TestWith(['.5ch', '6px', '6px'])]
    public function testInheritedCalculationsUseTheOriginalFontAndTheChildsContainingBlock(
        string $spacing, string $outer, string $inner,
    ): void {
        $html = '<style>section{width:200px;font-size:20px;line-height:24px;padding-inline:'.$spacing.'}'
            .'div{width:100px;font-size:16px;padding-inline:inherit}p{font-size:12px;padding-inline:inherit}</style>'
            .'<section><div><p>A</p></div></section>';
        $expected = str_replace(['16px;padding-inline:inherit', '12px;padding-inline:inherit'],
            ['16px;padding-inline:'.$outer, '12px;padding-inline:'.$inner], $html);
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testAutomaticMarginsUseTheSpaceAvailableToEachChild(): void
    {
        $html = '<style>section{width:200px;margin-inline:auto}p{width:80px;margin-inline:inherit}</style>'
            .'<section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '60px', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedSpacingIsIndependentOfMoreDistantAncestors(): void
    {
        $html = '<style>section{margin:6px;padding:8px}p{margin:inherit;padding:inherit}</style>'
            .'<section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '0', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function testGeneratedBlocksInheritSpacingFromTheirOriginatingElement(string $side): void
    {
        $html = '<style>p{font-size:20px;padding:.25em;margin:.25em}p::'.$side.'{content:"A";'
            .'display:block;font-size:12px;margin:inherit;padding:inherit}</style><p>B</p>';
        self::assertSame(Pdf::html(str_replace('inherit', '5px', $html))->output(), Pdf::html($html)->output());
    }

    public function testChildrenInheritSpacingFromDisclosureContent(): void
    {
        $html = '<style>details{padding:8px}details::details-content{font-size:20px;padding:.25em}'
            .'p{font-size:12px;padding:inherit}</style><details open><summary>A</summary><p>B</p></details>';
        self::assertSame(Pdf::html(str_replace('inherit', '5px', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedSpacingUsesTheFirstPrintableArea(): void
    {
        $html = '<style>@page{size:220px 160px;margin:10px}section{font-size:20px;padding:calc(1vw + .25em)}'
            .'p{font-size:12px;padding:inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '7px', $html))->output(), Pdf::html($html)->output());
    }

    public function testPageSpacingUsesTheRootFontAndSheetDimensions(): void
    {
        $html = '<style>html{font-size:20px;margin:10%;padding:calc(5% + .5em)}body{margin:8px}'
            .'@page{size:400px 200px;font-size:12px;margin:inherit;padding:inherit}</style>A';
        $page = Flow::read($html, new Paper())->paperFor('', 0);
        self::assertSame([20, 40, 20, 40], [$page->marginTopPx, $page->marginRightPx, $page->marginBottomPx, $page->marginLeftPx]);
        self::assertSame([20, 30, 20, 30], [$page->paddingTopPx, $page->paddingRightPx, $page->paddingBottomPx, $page->paddingLeftPx]);
    }

    public function testMarginBoxesInheritSpacingFromTheSelectedPage(): void
    {
        $html = '<style>html{font-size:20px;padding:.25em}@page{font-size:16px;padding:inherit;'
            .'@top-left{content:"Orders";font-size:12px;padding-inline:inherit}}'
            .'@page :left{padding-left:.5em}p+p{break-before:page}</style><p>A</p><p>B</p>';
        $expected = str_replace('padding-inline:inherit', 'padding-inline:5px', $html);
        $expected = str_replace('padding-left:.5em', 'padding-left:.5em;@top-left{padding-left:8px}', $expected);
        self::assertCount(2, Pdf::html($html)->papers);
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testMarginBoxesInheritPaperDefaultsAndAutomaticMargins(): void
    {
        $html = '<style>@page{margin-right:auto;padding-top:9px;@top-left{content:"A";margin:inherit;padding:inherit}}</style>A';
        $paper = new Paper(400, 300, 0, 40, 30, 20, 10, 1, 2, 3, 4);
        $box = Flow::read($html, $paper)->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame([40, null, 20, 10], $box['margin']);
        self::assertSame([9, 2, 3, 4], $box['padding']);
    }

    public function testInheritedSpacingOnTheRootIsZero(): void
    {
        $html = '<style>html{margin:8px;padding:6px;margin:inherit;padding:inherit}</style>A';
        self::assertSame(Pdf::html('A')->output(), Pdf::html($html)->output());
    }

    public function testInheritedZeroValuesOverridePaperDefaultsInPageRules(): void
    {
        $paper = new Paper(marginPx: 30, paddingLeftPx: 5, paddingTopPx: 4);
        $page = Pdf::html('<style>@page{margin:inherit;padding:inherit}</style>A', $paper)->paper;
        self::assertSame(0, $page->marginPx);
        self::assertSame($paper->widthPx, $page->printableWidthPx);
        self::assertSame($paper->heightPx, $page->printableHeightPx);
    }

    #[TestWith(['calc(10% - .5em)', 'Cover'])]
    #[TestWith(['calc(5% - .5em)', 'Note'])]
    public function testInheritedSpacingOnEmptyBlocksAffectsPageSelection(string $value, string $page): void
    {
        $html = '<style>@page{size:220px 160px;margin:10px}body{font-size:20px;padding-top:'.$value.'}'
            .'div{font-size:12px;padding-top:inherit;page:Cover}p{page:Note}</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
    }

    public function testInheritedSpacingCanChangePageBreaks(): void
    {
        $html = '<style>@page{size:160px 80px;margin:0}body{padding-block:5px}p{line-height:20px;padding-block:inherit}'
            .'</style><p>A</p><p>B</p><p>C</p>';
        self::assertCount(1, Pdf::html(str_replace('inherit', '0', $html))->papers);
        self::assertCount(2, Pdf::html($html)->papers);
        self::assertSame(Pdf::html(str_replace('inherit', '5px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['padding:inherit;padding-left:9px', 'padding:4px 4px 4px 9px'])]
    #[TestWith(['padding:inherit!important;padding-inline:8px', 'padding:4px'])]
    #[TestWith(['padding:inherit;padding:unset', 'padding:0'])]
    #[TestWith(['margin:inherit;margin-inline:initial', 'margin:4px 0'])]
    #[TestWith(['margin:inherit;margin:revert', 'margin:0'])]
    public function testInheritedSpacingRespectsTheCascade(string $css, string $expected): void
    {
        $html = '<style>section{margin:4px;padding:4px}p{%s}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(sprintf($html, $expected))->output(), Pdf::html(sprintf($html, $css))->output());
    }

    public function testVariableFallbacksAndFeatureQueriesForInheritedSpacing(): void
    {
        $html = '<style>section{margin:5px;padding:7px}@supports (margin-inline:inherit) and (padding:inherit)'
            .'{p{margin-inline:var(--gap, inherit);padding:var(--space, inherit)}}</style><section><p>A</p></section>';
        $control = '<section style="margin:5px;padding:7px"><p style="margin-inline:5px;padding:7px">A</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['p{padding:inherit 4px}'])]
    #[TestWith(['p{margin:1px inherit}'])]
    #[TestWith(['p{margin-inline:inherit auto}'])]
    #[TestWith(['p{padding-block:inherit inherit}'])]
    #[TestWith(['p{padding-side:inherit}'])]
    #[TestWith(['p{margin-left:calc(inherit + 1px)}'])]
    #[TestWith(['span{margin:inherit}'])]
    #[TestWith(['p::before{padding:inherit}'])]
    #[TestWith(['@page{padding:2px inherit}'])]
    #[TestWith(['@page{@top-left{margin:inherit 0}}'])]
    public function testInvalidCombinationsAndUnsupportedPropertiesAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }

    #[TestWith(['padding-top'])]
    #[TestWith(['margin-inline'])]
    public function testPagesCannotInheritViewportRelativeSpacing(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pages cannot inherit dimensions, margins, padding, border widths, outline widths or outline offsets expressed in viewport units. Use an absolute or font-relative length instead.');
        Pdf::html('<style>html{'.$name.':calc(1vw + 1em)}@page{'.$name.':inherit}</style>A');
    }

    #[TestWith(['<ul><li style="padding-left:inherit">A</li></ul>'])]
    #[TestWith(['<dl><dt>A</dt><dd><p style="margin-left:inherit">B</p></dd></dl>'])]
    public function testChildrenCanInheritListAndDescriptionIndentation(string $html): void
    {
        self::assertSame(Pdf::html(str_replace('inherit', '40px', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedVerticalPaddingReducesTheAvailableHeight(): void
    {
        $html = '<style>section{font-size:20px;padding-block:.5em}div{font-size:12px;height:80px;'
            .'box-sizing:border-box;padding-block:inherit}p{height:50%;background:navy}</style>'
            .'<section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '10px', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedPercentagesAreRecalculatedWhenPageWidthChanges(): void
    {
        $html = '<style>@page{size:200px 150px;margin:0}@page :left{size:300px 150px}'
            .'section{padding-inline:10%}p{padding-inline:inherit}p+p{break-before:page}</style>'
            .'<section><p>A</p><p>B</p></section>';
        $control = str_replace('p{padding-inline:inherit}p+p{', 'p{padding-inline:16px}p+p{padding-inline:24px;', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testInheritedLengthsDoNotAffectBorderOrOutlineRounding(): void
    {
        $html = '<style>section{font-size:20px;padding:.25em;border-width:.08em;outline-offset:-.08em}'
            .'p{font-size:12px;border:solid;outline:solid;padding:inherit;border-width:inherit;outline-offset:inherit}</style>'
            .'<section><p>A</p></section>';
        $control = str_replace('padding:inherit;border-width:inherit;outline-offset:inherit',
            'padding:5px;border-width:1px;outline-offset:-1px', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testInheritedPercentageMarginsUseTheMarginBoxsContainingBlock(): void
    {
        $html = '<style>@page{size:400px 300px;margin:20% 10%;@top-left{content:"A";margin:inherit}}</style>X';
        self::assertSame(Pdf::html(str_replace('inherit', '12px 32px', $html))->output(), Pdf::html($html)->output());
    }

    public function testPagesAndGeneratedBlocksInheritFromDifferentBoxes(): void
    {
        $html = '<style>html{font-size:20px;margin:1em}@page{margin:%s;margin-left:6px;font-size:12px;'
            .'@top-left{content:"A";margin-left:%s}}p{font-size:16px;margin-left:.5em}'
            .'p::before{content:"B";display:block;font-size:12px;margin-left:%s}</style><p>C</p>';
        $control = Pdf::html(sprintf($html, '20px', '6px', '8px'))->output();
        self::assertSame($control, Pdf::html(sprintf($html, 'inherit', 'inherit', 'inherit'))->output());
    }

    public function testAutomaticPageMarginsRemainAutomaticOnMarginBoxes(): void
    {
        $html = '<style>html{margin-inline:auto}@page{width:400px;margin-inline:inherit;'
            .'@top-left{content:"A";margin-inline:inherit}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame(208, $flow->paperFor('', 0)->marginLeftPx);
        self::assertSame([0, null, 0, null], $flow->marginsFor('', 0)['boxes']['top-left']['margin']);
    }
}
