<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class CssStringSpaceTest extends PaginationTestCase
{
    public function testSpacesAroundCountersSurviveMeasurementAndPdfOutput(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/css-string-spaces-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(2, $pages);
        $layout = new MarginLayout(null);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/Title <'.bin2hex('Box 1').'>', $bytes);
        foreach ([['One', '000080'], ['Two', '008000']] as $index => [$text, $color]) {
            $paper = $pdf->papers[$index];
            self::assertSame([144, 75], [$paper->widthPx, $paper->heightPx]);
            self::assertCount(1, $pages[$index]);
            self::assertSame($text, $pages[$index][0]->text);
            self::assertSame($color, $pages[$index][0]->color);
            $number = $index + 1;
            $boxes = $flow->marginsFor('', $index)['boxes'];
            $lines = iterator_to_array($layout->lines($paper, $boxes, $number, 2));
            self::assertSame([[[' ORDERS', 0, 18], ["Page  $number ", 42, 68]]], $this->lines([$lines]));
            self::assertSame(' Orders', $lines[0]->original);
            self::assertNull($lines[1]->original);
            self::assertSame(2.0, $lines[1]->wordSpacingPx);
            self::assertStringContainsString('31.50 5.25 Tm 1.500000 Tw <'.bin2hex("Page  $number ").'> Tj', $bytes);
        }
    }

    #[TestWith(["\"A\u{00a0}\u{00a0}B\u{200b}C\"", 'A  BC'])]
    #[TestWith(['"A\A0 B\200b C"', 'A BC'])]
    #[TestWith(['"A\00a0  B\00200BC"', 'A  BC'])]
    #[TestWith(['"A\0000a0B\200B" "C"', 'A BC'])]
    #[TestWith(["'A\\a0\r\nB\\200b\tC'", 'A BC'])]
    #[TestWith(['" A  " "\200B" "   B   "', 'A B'])]
    #[TestWith(['"  \a0" "\A0" counter(page) "\200b" counter(pages) "\a0  "', '  37 '])]
    #[TestWith(['"A&nbsp;B"', 'A&nbsp;B'])]
    #[TestWith(['"\200B"', ''])]
    #[TestWith(['"\A0"', ' '])]
    public function testLabelText(string $content, string $expected): void
    {
        $flow = Flow::read('<style>@page { @top-left { content: '.$content.' } }</style><p>X</p>', new Paper());
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame($expected, $box['content']->text(3, 7));
    }

    public function testBothEdgeSpacesCountTowardsTheWidthLimit(): void
    {
        $html = '<style>@page { margin:25px 0; font:20px/25px Courier;'
            .' @top-right { content:"\a0 X\200B\A0" } }</style><p>X</p>';
        self::assertStringContainsString('Tm <205820> Tj', Pdf::html($html, new Paper(36, 75, 0))->output());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must fit on one line');
        Pdf::html($html, new Paper(35, 75, 0));
    }

    public function testCustomBookmarkKeepsSpacingWithoutChangingThePrintedHeading(): void
    {
        $html = '<h1 style="bookmark-label: \'&nbsp;Or\200B ders\A0&nbsp;17\'">Summary</h1>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/Title <'.bin2hex(' Orders  17').'>', $pdf);
        self::assertStringContainsString('<'.bin2hex('Summary').'> Tj', $pdf);
    }

    #[TestWith(['Box&nbsp;1', '="Box\A0 1"', true])]
    #[TestWith(['Box&nbsp;1', '="Box 1"', false])]
    #[TestWith(['Box&#8203;1', '="Box1"', false])]
    #[TestWith(['Box&#8203;1', "=\"Box\u{200b}1\"", true])]
    #[TestWith(['Box&nbsp;1', '~="Box"', false])]
    #[TestWith(['Box&#8203;1', '~="Box"', false])]
    #[TestWith(['A Box&nbsp;1 B', "~=\"box\u{00a0}1\" i", true])]
    #[TestWith(['A Box&#8203;1 B', '~="Box\200b 1"', true])]
    public function testSelectorsMatchTheOriginalCharacters(string $title, string $condition, bool $matches): void
    {
        $pages = $this->pages('<p title="'.$title.'">Order</p>', 'p[title'.$condition.'] {color: navy}');
        self::assertSame($matches ? '000080' : '000000', $pages[0][0]->color);
    }

    #[TestWith(['p::after {content:"東京"}'])]
    #[TestWith(['p {string-set:章 "東京"}'])]
    #[TestWith(['h2 {bookmark-label:"東京"}'])]
    #[TestWith(['li {list-style-type:"東京"}'])]
    #[TestWith(['li::marker {content:"東京"}'])]
    #[TestWith(['q {quotes:"東" "京"}'])]
    #[TestWith(['@counter-style 章 {symbols:"東京"}'])]
    #[TestWith(['@page { @top-center {content:"\6771\4eac"} }'])]
    public function testGeneratedTextRequiresPrintableCharacters(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The CSS string contains a character outside Galley's supported text range.");
        Pdf::html('<style media="screen">[title="東京"] {color:navy}'.$css.'</style><p>X</p>');
    }

    #[TestWith(['\a0B'])]
    #[TestWith(['\200C'])]
    #[TestWith(['\0'])]
    #[TestWith(['\1f'])]
    #[TestWith(["\u{202f}"])]
    #[TestWith(["\u{2009}"])]
    public function testOtherUnsupportedCharactersStillFail(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page { @top-left { content:"'.$value.'" } }</style><p>X</p>');
    }
}
