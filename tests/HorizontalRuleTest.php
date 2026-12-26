<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class HorizontalRuleTest extends PaginationTestCase
{
    public function testTheDefaultWidthColorAndCenteringMatchTheUpstreamReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/html/rendering/non-replaced-elements/the-hr-element-0/hr.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/#ref\s*{([^}]+)}/', $html, $rule));
        self::assertSame(1, preg_match('/display: (\w+);/', $rule[1], $display));
        self::assertSame($display[1], Markup::defaultDisplay('hr'));
        self::assertSame(1, preg_match('/color: (\w+);/', $rule[1], $color));
        self::assertSame(1, preg_match('/border-width: (\d+px);/', $rule[1], $width));
        self::assertSame(1, preg_match('/margin: \S+ (\w+);/', $rule[1], $margin));
        $css = '<style>body {color:navy} .rule {width:62px;height:4px}</style>';
        $ref = '<div class="rule" style="margin-inline:'.$margin[1].'; border:'.$width[1].' solid '.$color[1].'"></div>';
        $input = $css.'<hr class="rule">';
        self::assertSame(Pdf::html($css.$ref)->output(), Pdf::html($input)->output());
        [$page] = $this->pages('<hr class="rule">', '.rule {width:62px;height:4px}');
        self::assertCount(4, $page);
        self::assertContainsEquals(new Rectangle('808080', 24, 4, 64, 1), $page);
        self::assertContainsEquals(new Rectangle('808080', 24, 9, 64, 1), $page);
        self::assertContainsEquals(new Rectangle('808080', 24, 5, 1, 4), $page);
        self::assertContainsEquals(new Rectangle('808080', 87, 5, 1, 4), $page);
    }

    public function testRulesFitBetweenLinesAndUseTheWidthOfTheirOwnSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/horizontal-rule-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['One', 10, 14], ['Two', 10, 36]],
            [['Three', 10, 18], ['Four', 10, 38]],
        ], $this->lines($pages));
        self::assertCount(4, $pages[0]);
        self::assertCount(3, $pages[1]);
        self::assertContainsEquals(new Rectangle('808080', 10, 20, 120, 1), $pages[0]);
        self::assertContainsEquals(new Rectangle('808080', 10, 21, 120, 1), $pages[0]);
        self::assertContainsEquals(new Rectangle('000080', 50, 0, 80, 4), $pages[1]);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(4, substr_count($pdf->output(), '/S /P '));
        self::assertSame(3, substr_count($pdf->output(), '/Artifact BMC'));
        self::assertStringNotContainsString('/Outlines', $pdf->output());
    }

    #[TestWith(['<hr>'])]
    #[TestWith(['<HR/>'])]
    #[TestWith(['<hr lang="en" />'])]
    #[TestWith(['<hr hidden style="display:block">'])]
    public function testTheRuleClosesThePreviousParagraphAndAddsNoText(string $rule): void
    {
        $html = '<p>A'.$rule.'B';
        $pages = $this->pages($html, '', '@page {size:112px 50px;margin:4px 8px}');
        self::assertSame([[['A', 8, 18], ['B', 8, 40]]], $this->lines($pages));
        $output = Pdf::html($html)->output();
        self::assertSame(2, substr_count($output, '/S /P '));
        self::assertSame(2, substr_count($output, ' Tj'));
    }

    #[TestWith(['', 'cover', 12])]
    #[TestWith(['style="border-color:transparent"', 'cover', 12])]
    #[TestWith(['style="border:none; height:2px"', 'cover', 12])]
    #[TestWith(['style="border-block-style:none"', 'body', 24])]
    #[TestWith(['style="border-width:0"', 'body', 24])]
    #[TestWith(['style="border:initial"', 'body', 24])]
    #[TestWith(['hidden', 'body', 24])]
    public function testOnlyARuleWithHeightSelectsTheFirstNamedPage(string $attributes, string $name, int $left): void
    {
        $html = '<style>@page cover {size:120px 40px;margin:0} @page body {size:240px 40px;margin:0}'
            .'hr {page:cover} p {page:body;margin-left:10vw}</style><hr '.$attributes.'><p>A</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame($name, $flow->firstPageName);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount($name === 'cover' ? 2 : 1, $pages);
        self::assertSame([['A', $left, 14]], $this->lines($pages)[array_key_last($pages)]);
    }

    public function testACenteredRuleRetainsHalfPixelMarginsInThePdf(): void
    {
        $html = '<style>@page {size:120px 40px;margin:4px 8px}</style><hr style="width:65px">';
        $pdf = Pdf::html($html)->output();
        preg_match_all('/([\d.]+) ([\d.]+) ([\d.]+) ([\d.]+) re f/', $pdf, $fills);
        self::assertEquals([19.875, 19.875], $fills[1]);
        self::assertEquals([26.25, 25.5], $fills[2]);
        self::assertEquals([50.25, 50.25], $fills[3]);
        self::assertEquals([0.75, 0.75], $fills[4]);
    }

    public function testTheCascadeCanSetIndividualBordersAndOverrideAutomaticMargins(): void
    {
        $css = 'body {color:teal} hr {width:50%;color:inherit;box-sizing:border-box;margin-inline-start:0}'
            .'hr[data-kind] {border-block-start:3px solid!important}';
        [$page] = $this->pages('<hr data-kind="total" style="border-top:1px solid navy">', $css);
        self::assertContainsEquals(new Rectangle('008080', 8, 4, 48, 3), $page);
        self::assertContainsEquals(new Rectangle('008080', 8, 7, 48, 1), $page);
    }

    public function testAvoidAfterKeepsTheRuleWithTheNextParagraph(): void
    {
        $body = '<p>One</p><hr><p>Two</p>';
        $paper = '@page {size:120px 40px;margin:0}';
        $pages = $this->pages($body, 'hr {break-after:avoid}', $paper);
        self::assertSame([[['One', 0, 14]], [['Two', 0, 16]]], $this->lines($pages));
        self::assertCount(1, $pages[0]);
        self::assertContainsEquals(new Rectangle('808080', 0, 0, 120, 1), $pages[1]);
    }

    #[TestWith(['<hr></hr>'])]
    #[TestWith(['<hr width="40">'])]
    #[TestWith(['<hr color="red">'])]
    #[TestWith(['<hr hidden noshade>'])]
    #[TestWith(['<hr align="left">'])]
    #[TestWith(['<hr size="4">'])]
    #[TestWith(['<hr style="display:inline">'])]
    public function testUnsupportedMarkupIsRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
