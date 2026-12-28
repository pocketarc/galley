<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedDimensionTest extends TestCase
{
    #[TestWith(['width', 'inline-size', 'width:32px'])]
    #[TestWith(['height', 'block-size', 'height:32px'])]
    #[TestWith(['min-width', 'min-inline-size', 'width:32px'])]
    #[TestWith(['min-height', 'min-block-size', 'height:32px'])]
    #[TestWith(['max-width', 'max-inline-size', 'max-width:32px'])]
    #[TestWith(['max-height', 'max-block-size', 'height:120px;max-height:32px'])]
    public function testBlocksInheritPhysicalAndLogicalSizes(string $physical, string $logical, string $initial): void
    {
        foreach ([[$physical, $logical], [$logical, $physical]] as [$parent, $child]) {
            $html = '<style>section{'.$parent.':80px}p{background:navy;'.$initial.';%s}</style>'
                .'<section><p>A</p></section>';
            $expected = Pdf::html(sprintf($html, $physical.':80px'))->output();
            self::assertNotSame(Pdf::html(sprintf($html, ''))->output(), $expected);
            self::assertSame($expected, Pdf::html(sprintf($html, $child.':INHERIT'))->output());
        }
    }

    #[TestWith(['width', '100px'])]
    #[TestWith(['height', '60px'])]
    public function testInheritedPercentagesAreRelativeToTheChildsContainingBlock(string $property, string $expected): void
    {
        $html = '<style>body{width:400px;height:240px}section{'.$property.':50%}'
            .'p{background:navy;'.$property.':inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', $expected, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(50% + 1em)', '130px', '85px'])]
    #[TestWith(['min(50%, 8em)', '80px', '40px'])]
    #[TestWith(['clamp(3lh, 50%, 9em)', '90px', '72px'])]
    #[TestWith(['6ch', '72px', '72px'])]
    public function testInheritedCalculationsUseTheOriginalFont(string $width, string $middle, string $inner): void
    {
        $html = '<style>body{width:400px}section{width:'.$width.';font-size:20px;line-height:24px}'
            .'div{background:green;font-size:12px;width:inherit}p{background:navy;font-size:10px;inline-size:inherit}'
            .'</style><section><div><p>A</p></div></section>';
        $control = str_replace(['width:inherit', 'inline-size:inherit'], ['width:'.$middle, 'inline-size:'.$inner], $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['min-width:5em', 'width:30px;min-width:inherit', 'width:100px'])]
    #[TestWith(['max-width:75%', 'max-width:inherit', 'width:225px'])]
    #[TestWith(['min-height:2lh', 'height:20px;min-block-size:inherit', 'height:48px'])]
    #[TestWith(['max-height:3em', 'height:100px;max-height:inherit', 'height:60px'])]
    public function testInheritedSizeLimitsApplyToTheChildsPreferredSize(string $parent, string $child, string $expected): void
    {
        $html = '<style>body{width:400px}section{font-size:20px;line-height:24px;'.$parent.'}'
            .'p{font-size:12px;background:navy;'.$child.'}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace($child, $expected, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['width', 'auto'])]
    #[TestWith(['min-width', 'auto'])]
    #[TestWith(['max-width', 'none'])]
    #[TestWith(['height', 'auto'])]
    #[TestWith(['min-height', 'auto'])]
    #[TestWith(['max-height', 'none'])]
    public function testAutoAndNoneAreInheritedUnchanged(string $property, string $keyword): void
    {
        $html = '<style>section{'.$property.':'.$keyword.'}p{background:navy;'.$property.':60px;'.$property.':inherit}'
            .'</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', $keyword, $html))->output(), Pdf::html($html)->output());
    }

    public function testTheRootUsesInitialSizes(): void
    {
        $html = '<style>html{width:120px;height:60px;width:inherit;height:inherit;max-width:inherit;min-height:inherit}'
            .'p{background:navy;height:50%}</style><p>A</p>';
        self::assertSame(Pdf::html('<p style="background:navy;height:50%">A</p>')->output(), Pdf::html($html)->output());
    }

    public function testAChildInheritsSizesFromItsImmediateParent(): void
    {
        $html = '<style>section{width:50%;height:80px}p{width:inherit;height:inherit;background:navy}</style>'
            .'<section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', 'auto', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function testGeneratedBlocksInheritSizesFromTheirOriginatingElement(string $side): void
    {
        $html = '<style>p{font-size:20px;width:50%;min-height:2em}p::'.$side.'{content:"A";display:block;'
            .'font-size:12px;background:navy;width:inherit;min-height:inherit}</style><p>B</p>';
        $control = str_replace('width:inherit;min-height:inherit', 'width:180px;min-height:40px', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testChildrenInheritSizesFromDisclosureContent(): void
    {
        $html = '<style>details{width:240px}details::details-content{max-width:50%}'
            .'p{font-size:12px;max-width:inherit;background:navy}</style><details open><summary>A</summary><p>B</p></details>';
        self::assertSame(Pdf::html(str_replace('inherit', '60px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(.5em - 9px)', 'Cover'])]
    #[TestWith(['calc(.5em - 10px)', 'Note'])]
    #[TestWith(['calc(5vw - .5em)', 'Note'])]
    public function testInheritedHeightsCanAffectFirstPageSelection(string $value, string $page): void
    {
        $html = '<style>@page{size:220px 160px;margin:10px}body{font-size:20px;min-height:'.$value.'}'
            .'div{font-size:12px;min-height:inherit;page:Cover}p{page:Note}</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
    }

    #[TestWith(['50%'])]
    #[TestWith(['calc(0% + 3em)'])]
    public function testPercentageHeightsRequireADefiniteContainingBlockHeight(string $height): void
    {
        $html = '<style>section{height:'.$height.'}p{background:navy;height:inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', 'auto', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedHeightIsRelativeToTheParentsContentArea(): void
    {
        $html = '<style>body{height:240px}section{height:50%;padding:10px;box-sizing:border-box}'
            .'p{height:inherit;background:navy}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '50px', $html))->output(), Pdf::html($html)->output());
    }

    public function testPagesInheritSizesFromTheRoot(): void
    {
        $html = '<style>html{font-size:20px;line-height:24px;width:12em;height:5lh;max-width:10em;min-height:7lh}'
            .'@page{size:400px 300px;font-size:12px;line-height:16px;inline-size:inherit;block-size:inherit;'
            .'max-inline-size:inherit;min-block-size:inherit}</style>A';
        $page = Flow::read($html, new Paper())->paperFor('', 0);
        self::assertSame(200, $page->printableWidthPx);
        self::assertSame(168, $page->printableHeightPx);
    }

    public function testMarginBoxesInheritSizesFromTheSelectedPage(): void
    {
        $html = '<style>@page{width:320px;height:180px;@top-left{content:"Orders";inline-size:inherit;block-size:inherit}}'
            .'@page :left{width:240px;height:200px}</style>X';
        $flow = Flow::read($html, new Paper());
        foreach ([[320, 180], [240, 200]] as $index => $size) {
            $box = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame($size, [$box['width'], $box['height']]);
        }
    }

    public function testInheritedSizeLimitsAreRelativeToTheMarginBoxDimensions(): void
    {
        $html = '<style>@page{size:400px 300px;margin:40px auto;max-width:50%;'
            .'@top-left{content:"A";width:180px;max-inline-size:inherit;background:navy}}</style>X';
        $control = Pdf::html(str_replace('inherit', '100px', $html))->output();
        self::assertNotSame(Pdf::html(str_replace('inherit', 'none', $html))->output(), $control);
        self::assertSame($control, Pdf::html($html)->output());
    }

    public function testInheritedViewportUnitsAreRelativeToTheFirstPrintableArea(): void
    {
        $html = '<style>@page{size:220px 160px;margin:10px}@page :left{size:320px 160px}'
            .'section{font-size:20px;width:calc(25vw + .5em)}p{font-size:12px;width:30px;width:inherit;background:navy}'
            .'p+p{break-before:page}</style><section><p>A</p><p>B</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '60px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['width'])]
    #[TestWith(['block-size'])]
    #[TestWith(['min-width'])]
    #[TestWith(['min-block-size'])]
    #[TestWith(['max-inline-size'])]
    #[TestWith(['max-height'])]
    public function testPagesCannotInheritViewportRelativeDimensions(string $property): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pages cannot inherit dimensions, margins, padding, border widths, outline widths or outline offsets expressed in viewport units. Use an absolute or font-relative length instead.');
        Pdf::html('<style>html{'.$property.':calc(50vw + 1em)}@page{'.$property.':inherit}</style>X');
    }

    #[TestWith(['inline-size:inherit;width:100px', '100px'])]
    #[TestWith(['inline-size:inherit!important;width:100px', '110px'])]
    #[TestWith(['width:100px;inline-size:inherit', '110px'])]
    #[TestWith(['width:inherit;inline-size:unset', 'auto'])]
    #[TestWith(['width:inherit;inline-size:revert', 'auto'])]
    public function testLogicalAndPhysicalPropertyNamesShareTheCascade(string $css, string $expected): void
    {
        $html = '<style>body{width:440px}section{inline-size:50%}p{background:navy;'.$css.'}</style>'
            .'<section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace($css, 'width:'.$expected, $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedSizesAreValidInFeatureQueriesAndVariableFallbacks(): void
    {
        $html = '<style>section{width:50%;min-height:40px}p{background:navy}'
            .'@supports (inline-size:inherit) and (min-height:inherit){p{width:var(--w, inherit);min-block-size:inherit}}'
            .'</style><section><p>A</p></section>';
        $expected = '<section style="width:50%;min-height:40px"><p style="background:navy;width:180px;min-height:40px">A</p></section>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['p{width:inherit 1px}'])]
    #[TestWith(['p{max-height:inherit none}'])]
    #[TestWith(['p{min-inline-size:calc(inherit + 1px)}'])]
    #[TestWith(['span{width:inherit}'])]
    #[TestWith(['p::after{height:inherit}'])]
    #[TestWith(['@page{width:inherit 1px}'])]
    #[TestWith(['@page{@top-left{content:"A";height:inherit 1px}}'])]
    public function testInvalidValuesAndUnsupportedPropertiesAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }

    public function testInheritedWidthsAdjustToTheAvailableWidthAcrossPageBreaks(): void
    {
        $html = '<style>@page{size:200px 100px;margin:0}@page :left{size:300px 100px}'
            .'section{width:50%}p{background:navy;width:inherit}p+p{break-before:page}</style>'
            .'<section><p>A</p><p>B</p></section>';
        $control = str_replace('width:inherit}p+p{', 'width:50px}p+p{width:75px;', $html);
        self::assertCount(2, Pdf::html($html)->papers);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testInheritedSizesUseTheChildsBoxSizing(): void
    {
        $html = '<style>section{width:200px}p{width:inherit;box-sizing:border-box;padding:20px;background:navy content-box}'
            .'</style><section><p>A</p></section>';
        $control = str_replace('width:inherit;box-sizing:border-box', 'width:160px;box-sizing:content-box', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testInheritedDimensionsCanChangePagination(): void
    {
        $html = '<style>@page{size:160px 60px;margin:0}body{min-height:40px}p{min-height:inherit}</style>'
            .'<p>A</p><p>B</p><p>C</p>';
        self::assertCount(1, Pdf::html(str_replace('inherit', 'auto', $html))->papers);
        self::assertCount(3, Pdf::html($html)->papers);
        self::assertSame(Pdf::html(str_replace('inherit', '40px', $html))->output(), Pdf::html($html)->output());
    }

    public function testPageAndMarginBoxDefaultsDoNotCopyUsedSizes(): void
    {
        $html = '<style>@page{size:300px 180px;margin:40px;width:inherit;height:inherit;'
            .'@top-left{content:"A";width:inherit;height:inherit;max-width:inherit;min-height:inherit}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame(220, $flow->paperFor('', 0)->printableWidthPx);
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        foreach (['width', 'height', 'max-width', 'min-height'] as $name) {
            self::assertNull($box[$name]);
        }
    }

    public function testInheritedPercentagesAreRelativeToTheOriginalSheetDimensions(): void
    {
        $html = '<style>html{width:50%;height:60%}@page{size:400px 300px;margin:auto;width:inherit;height:inherit}</style>X';
        $page = Flow::read($html, new Paper())->paperFor('', 0);
        self::assertSame([200, 180], [$page->printableWidthPx, $page->printableHeightPx]);
        self::assertSame([100, 60], [$page->marginLeftPx, $page->marginTopPx]);
    }

    public function testInheritedDimensionsCanUseDifferentPageFonts(): void
    {
        $html = '<style>html{font-size:20px;min-width:4em}@page{font-size:16px;min-width:inherit;width:10em;'
            .'@top-left{content:"Orders";font-size:12px;width:inherit;min-width:inherit}}@page :left{font-size:18px}</style>X';
        $flow = Flow::read($html, new Paper());
        foreach ([160, 180] as $index => $width) {
            $box = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame($width, $box['width']->pixels(null));
            self::assertSame(80, $box['min-width']->pixels(null));
        }
    }

    public function testInheritedSizesAreIndependentOfTheParentsSizeLimits(): void
    {
        $html = '<style>body{width:400px}section{width:50%;max-width:120px}p{width:inherit;background:navy}'
            .'</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '60px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['width'])]
    #[TestWith(['height'])]
    public function testInheritedPageDimensionsMustLeaveRoomForContent(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>html{'.$name.':100px}@page{'.$name.':inherit;box-sizing:border-box;padding:60px}</style>X');
    }

    public function testInheritedHeightsCanCombinePercentagesAndLengths(): void
    {
        $html = '<style>body{height:180px}section{height:calc(50% + .5em);font-size:20px}'
            .'p{font-size:12px;height:inherit;background:navy}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '60px', $html))->output(), Pdf::html($html)->output());
    }

    public function testInheritedSizeCalculationsPreserveFractionalValues(): void
    {
        $html = '<style>body{width:401px}section{font-size:21px;width:calc(50% + .5em)}'
            .'p{font-size:12px;width:inherit;background:navy}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '116px', $html))->output(), Pdf::html($html)->output());
    }
}
