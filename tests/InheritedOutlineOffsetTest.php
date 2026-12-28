<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedOutlineOffsetTest extends TestCase
{
    #[TestWith(['.2em', 4])]
    #[TestWith(['-.25lh', -6])]
    #[TestWith(['.5ch', 6])]
    #[TestWith(['-.25rem', -4])]
    #[TestWith(['-2.9px', -2])]
    #[TestWith(['.5px', 1])]
    #[TestWith(['calc(.2em - 4.5px)', -1])]
    #[TestWith(['min(.2em, 5px)', 4])]
    #[TestWith(['clamp(-5px, -.25lh, 0px)', -5])]
    public function testInheritedLengthsUseTheParentFontAndKeepTheirSign(string $offset, int $pixels): void
    {
        $html = '<style>html{font-size:16px}section{font-size:20px;line-height:24px;outline-offset:'.$offset.'}'
            .'div{font-size:14px;outline-offset:inherit}p{font-size:12px;line-height:16px;outline:2px solid;'
            .'outline-offset:inherit}</style><section><div><p>A</p></div></section>';
        $control = Pdf::html(str_replace('inherit', $pixels.'px', $html))->output();
        self::assertNotSame(Pdf::html(str_replace('inherit', '0', $html))->output(), $control);
        self::assertSame($control, Pdf::html($html)->output());
    }

    #[TestWith(['2px dotted navy', -2])]
    #[TestWith(['5px double navy', -5])]
    #[TestWith(['7px auto', -3])]
    #[TestWith(['1px solid;outline-width:4px', -4])]
    public function testInheritedInsetUsesTheChildOutlineWidth(string $outline, int $offset): void
    {
        $html = '<style>section{outline:6px solid navy;outline-offset:inset}'
            .'section > p{outline:'.$outline.';outline-offset:INHERIT}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('INHERIT', $offset.'px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['outline-offset:inherit;outline:2px solid', 'outline:2px solid;outline-offset:4px'])]
    #[TestWith(['outline-offset:inherit;outline:inherit', 'outline:6px dashed;outline-offset:4px'])]
    #[TestWith(['outline-offset:1px!important;outline-offset:inherit;outline:inherit', 'outline:6px dashed;outline-offset:1px'])]
    public function testOutlineOffsetInheritanceIsIndependentOfTheOutlineShorthand(string $css, string $expected): void
    {
        $html = '<style>section{outline:6px dashed;outline-offset:4px}p{margin:12px;%s}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(sprintf($html, $expected))->output(), Pdf::html(sprintf($html, $css))->output());
    }

    public function testRootOutlineOffsetDefaultsToZero(): void
    {
        $html = '<style>html{outline:solid;outline-offset:6px;outline-offset:inherit}</style>X';
        self::assertSame(Pdf::html(str_replace('inherit', '0', $html))->output(), Pdf::html($html)->output());
    }

    public function testOffsetsAreInheritedFromTheImmediateParent(): void
    {
        $html = '<style>section{outline-offset:6px}p{outline:dotted;outline-offset:inherit}</style>'
            .'<section><div><p>A</p></div></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '0', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function testGeneratedBlocksInheritTheOriginatingElementOffset(string $side): void
    {
        $html = '<style>p{font-size:20px;outline-offset:-.25em}p::'.$side.'{content:"A";display:block;'
            .'font-size:12px;outline:solid;outline-offset:inherit}</style><p>B</p>';
        self::assertSame(Pdf::html(str_replace('inherit', '-5px', $html))->output(), Pdf::html($html)->output());
    }

    public function testOffsetsAreInheritedFromDisclosureContent(): void
    {
        $html = '<style>details{outline-offset:10px}details::details-content{outline-offset:4px}'
            .'p{outline:solid;outline-offset:inherit}</style><details open><summary>A</summary><p>B</p></details>';
        self::assertSame(Pdf::html(str_replace('inherit', '4px', $html))->output(), Pdf::html($html)->output());
    }

    public function testPageOffsetsUseTheRootFontAndMarginBoxesInheritFromTheSelectedPage(): void
    {
        $html = '<style>html{font-size:20px;outline-offset:-.25em}body{outline-offset:7px}'
            .'@page{font-size:16px;outline:dotted;outline-offset:inherit;'
            .'@top-left{content:"A";font-size:12px;outline:solid;outline-offset:inherit}}'
            .'@page :left{outline-offset:.25em}p+p{break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        foreach ([-5, 4] as $index => $expected) {
            self::assertSame($expected, $flow->pageOutlineFor('', $index)[2]);
            self::assertSame($expected, $flow->marginsFor('', $index)['boxes']['top-left']['outline'][2]);
        }
        self::assertCount(2, Pdf::html($html)->papers);
    }

    public function testMarginBoxInsetUsesTheMarginBoxOutlineWidth(): void
    {
        $html = '<style>@page{outline:6px solid;outline-offset:inset;'
            .'@top-left{content:"Orders";outline:2px dotted;outline-offset:inherit}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame(-6, $flow->pageOutlineFor('', 0)[2]);
        self::assertSame(-2, $flow->marginsFor('', 0)['boxes']['top-left']['outline'][2]);
    }

    public function testVariableFallbacksAndFeatureQueries(): void
    {
        $html = '<style>section{outline-offset:5px}p{outline:solid}'
            .'@supports (outline-offset:inherit){p{outline-offset:var(--offset, inherit)}}</style><section><p>A</p></section>';
        $control = '<section><p style="outline:solid;outline-offset:5px">A</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['p{outline-offset:inherit inset}'])]
    #[TestWith(['p{outline-offset:1px inherit}'])]
    #[TestWith(['p{outline-offset:calc(inherit + 1px)}'])]
    #[TestWith(['span{outline-offset:inherit}'])]
    #[TestWith(['p::before{outline-offset:inherit}'])]
    #[TestWith(['@page{outline-offset:inherit 1px}'])]
    #[TestWith(['@page{@top-left{outline-offset:inset inherit}}'])]
    public function testInvalidOffsetsAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }

    public function testPagesCannotInheritViewportRelativeOffsets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pages cannot inherit dimensions, margins, padding, border widths, outline widths or outline offsets expressed in viewport units. Use an absolute or font-relative length instead.');
        Pdf::html('<style>html{outline-offset:calc(1em + 1vw)}@page{outline:solid;outline-offset:inherit}</style>A');
    }

    public function testInheritedOffsetsUseTheFirstPrintableArea(): void
    {
        $html = '<style>@page{size:220px 160px;margin:10px}section{font-size:20px;outline-offset:calc(1vw - .25em)}'
            .'p{font-size:12px;outline:solid;outline-offset:inherit}</style><section><p>A</p></section>';
        self::assertSame(Pdf::html(str_replace('inherit', '-3px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['revert'])]
    public function testOutlineOffsetResetsOverrideInheritance(string $reset): void
    {
        $html = '<style>body{outline-offset:6px}p{outline:dotted;outline-offset:inherit;outline-offset:'.$reset.'}</style><p>A</p>';
        self::assertSame(Pdf::html('<p style="outline:dotted">A</p>')->output(), Pdf::html($html)->output());
    }

    public function testInheritedOffsetsDoNotChangePagination(): void
    {
        $html = '<style>@page{size:140px 60px;margin:0}body{outline-offset:6px}p{outline:solid;outline-offset:inherit}'
            .'</style><p>A</p><p>B</p><p>C</p>';
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html(str_replace('inherit', '6px', $html))->output(), $pdf->output());
    }
}
