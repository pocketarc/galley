<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockBackgroundClipTest extends PaginationTestCase
{
    public function testOnlyTheFirstAndLastFragmentsHaveVerticalPadding(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-background-clip-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['Ticket 42', 24, 31], ['Gate 12', 24, 51]], [['Seat 16A', 28, 22], ['Zone 4', 28, 42]]],
            $this->lines($pages));
        self::assertEquals(new Rectangle('ffff00', 24, 17, 112, 40), $pages[0][0]);
        self::assertEquals(new Rectangle('ffff00', 28, 8, 144, 40), $pages[1][0]);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    #[TestWith(['background:yellow content-box'])]
    #[TestWith(['background:CoNtEnT-BoX#ff0'])]
    #[TestWith(['background:padding-box yellow content-box'])]
    #[TestWith(['background:rgb(255, 255, 0)content-box'])]
    #[TestWith(['background:none border-box content-box hsl(60 100% 50%)'])]
    #[TestWith(['background-color:yellow;background-clip:content-box'])]
    #[TestWith(['background-clip:content-box;background-color:yellow'])]
    #[TestWith(['background-clip:content-box!important;background:yellow'])]
    #[TestWith(['background:content-box;background-color:currentColor;color:yellow'])]
    #[TestWith(['background:transparent content-box;background-color:yellow'])]
    public function testContentBoxExcludesPaddingAndAsymmetricBorders(string $css): void
    {
        $block = 'p {border:solid navy;border-width:2px 3px 5px 7px;padding:4px 5px 6px 8px;'.$css.'}';
        [$page] = $this->pages('<p>A</p>', $block, '@page {size:160px 80px;margin:0}');
        self::assertContainsEquals(new Rectangle('ffff00', 15, 6, 137, 20), $page);
        self::assertContainsEquals(new Rectangle('000080', 0, 32, 160, 5), $page);
        self::assertSame([['A', 15, 20]], $this->lines([$page])[0]);
    }

    #[TestWith(['background:yellow'])]
    #[TestWith(['background:yellow border-box'])]
    #[TestWith(['background:content-box padding-box yellow'])]
    #[TestWith(['background-color:yellow;background-clip:padding-box'])]
    #[TestWith(['background-color:yellow;background-clip:initial'])]
    #[TestWith(['background-color:yellow;background-clip:unset'])]
    #[TestWith(['background:none;background-color:yellow'])]
    #[TestWith(['background:initial;background-color:yellow'])]
    #[TestWith(['background:unset;background-color:yellow'])]
    public function testAResetRestoresTheFillBehindPadding(string $rule): void
    {
        $css = 'p {padding:3px 5px;border:2px solid;background-clip:content-box;'.$rule.'}';
        [$page] = $this->pages('<p>A</p>', $css, '@page {size:100px 50px;margin:0}');
        self::assertContainsEquals(new Rectangle('ffff00', 2, 2, 96, 26), $page);
    }

    public function testTheClipDoesNotInheritAndEmptyContentPaintsNothing(): void
    {
        $css = 'div {background:red content-box;padding:4px} p {padding:5px;background-color:yellow}';
        [$page] = $this->pages('<div></div><div><p>A</p></div>', $css, '@page {size:100px 60px;margin:0}');
        self::assertCount(3, $page);
        self::assertEquals(new Rectangle('ff0000', 4, 12, 92, 30), $page[0]);
        self::assertEquals(new Rectangle('ffff00', 4, 12, 92, 30), $page[1]);
    }

    public function testFixedHeightAndAutomaticMarginsLocateTheContentBox(): void
    {
        $css = 'p {margin:auto;width:80px;height:44px;box-sizing:border-box;border:2px solid;'
            .'padding:3px 5px 7px 9px;background:yellow content-box}';
        [$page] = $this->pages('<p>A</p>', $css, '@page {size:151px 60px;margin:0}');
        self::assertContainsEquals(new Rectangle('ffff00', 46.5, 5, 62, 30), $page);
    }

    public function testSpecifyingOnlyABoxClearsTheColor(): void
    {
        $html = '<style>p {background:navy;background:content-box}</style><p>A</p>';
        self::assertSame(Pdf::html('<p>A</p>')->output(), Pdf::html($html)->output());
    }

    public function testPageBodyAndInlinePaintingAreasAreUnchanged(): void
    {
        $html = '<style>@page {background:blue} body {padding:10px;background:yellow}'
            .'span {background:green}</style><p><span>A</span></p>';
        $reference = Pdf::html($html)->output();
        foreach (['border-box', 'padding-box', 'content-box'] as $clip) {
            $actual = str_replace('}', ';background-clip:'.$clip.'}', $html);
            self::assertSame($reference, Pdf::html($actual)->output());
        }
    }

    #[TestWith(['background-clip:text'])]
    #[TestWith(['background-clip:border-box padding-box'])]
    #[TestWith(['background-clip:content-box, padding-box'])]
    #[TestWith(['background:content-box border-box content-box'])]
    #[TestWith(['background:yellow content-box red'])]
    #[TestWith(['background:initial padding-box'])]
    #[TestWith(['background:none none'])]
    #[TestWith(['background-color:yellow padding-box'])]
    #[TestWith(['background:rgb(0 0 0 / .5 .5) content-box'])]
    public function testMalformedOrUnsupportedLayersFailInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p {'.$rule.'}}</style><p>A</p>');
    }
}
