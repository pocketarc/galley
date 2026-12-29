<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockFontSizeTest extends PaginationTestCase
{
    public function testMixedSizesAcrossAPageBreakKeepTheHeadingDestinationAndThePageFont(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-font-size-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['Orders', 20, 44], ['01234', 20, 77]],
            [['56789', 20, 41], ['Paid', 20, 81]],
        ], $this->lines($pages));
        self::assertSame([24, 20, 20, 12], array_column(array_merge(...$pages), 'fontSizePx'));
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/XYZ 15.00 66.75 null', $bytes);
        self::assertSame(1, substr_count($bytes, '/S /H1 '));
        self::assertSame(2, substr_count($bytes, '/S /P '));
        self::assertSame(1, preg_match('~/Kids \[(\d+) 0 R (\d+) 0 R\]~', $bytes, $kids));
        self::assertStringContainsString("/Pg {$kids[1]} 0 R /MCID 1 >> << /Type /MCR /Pg {$kids[2]} 0 R /MCID 0", $bytes);
        foreach ([
            ['18.00', '15.00 51.00', 'Orders'],
            ['15.00', '15.00 26.25', '01234'],
            ['15.00', '15.00 53.25', '56789'],
            ['9.00', '15.00 23.25', 'Paid'],
            ['12.00', '91.80 4.50', 'Page 1'],
            ['12.00', '91.80 4.50', 'Page 2'],
        ] as [$size, $position, $text]) {
            self::assertStringContainsString("/F1 {$size} Tf 1 0 0 1 {$position} Tm <".bin2hex($text).'> Tj', $bytes);
        }
    }

    #[TestWith(['normal', 13])]
    #[TestWith(['1.5', 15])]
    #[TestWith(['150%', 30])]
    #[TestWith(['1.5em', 30])]
    #[TestWith(['30px', 30])]
    public function testInheritedLineHeightAfterTwoSizeChanges(string $height, int $expected): void
    {
        $pages = $this->pages('<article><p>A<br>B</p></article>',
            'body {font-size:20px;line-height:'.$height.'} article {font-size:80%} p {font-size:62.5%}',
            '@page {size:100px 60px;margin:0}');
        self::assertCount(1, $pages);
        [$first, $second] = $pages[0];
        self::assertSame(10, $first->fontSizePx);
        self::assertSame($expected, $second->baselinePx - $first->baselinePx);
    }

    public function testNestedBlocksResolveSizesBeforeTheirOwnDimensionsAndKeepInheritedSpacing(): void
    {
        $css = 'html {font-size:20px;line-height:30px} section {font-size:1.2em;line-height:1.5;font-family:Times;'
            .'text-indent:1ch;letter-spacing:0.25em;word-spacing:0.5lh}'
            .'p {font-family:Courier;font-size:1ch;line-height:0.5lh;padding-left:1em;padding-top:1lh;'
            .'margin-left:1rem;width:10ch}';
        $body = '<section><p>A B</p></section>';
        $html = '<style>'.$css.'</style>'.$body;
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0))));
        self::assertSame([[['A B', 44, 31]]], $this->lines($pages));
        $line = $pages[0][0];
        self::assertSame(Font::Courier, $line->font);
        self::assertSame(12, $line->fontSizePx);
        self::assertSame(6.0, $line->letterSpacingPx);
        self::assertSame(18.0, $line->wordSpacingPx);
        $pixels = '<style>p {font-size:12px;line-height:18px;padding-left:12px;padding-top:18px;'
            .'text-indent:12px;letter-spacing:6px;word-spacing:18px;margin-left:20px;width:72px}</style>';
        self::assertSame(Pdf::html($pixels.$body)->output(), Pdf::html($html)->output());
    }

    public function testLineHeightAlonePreservesTheInheritedFontWithoutAddingFamilyOrWeightDeclarations(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><html style="font-family:Times;font-weight:bold">'
            .'<p style="line-height:2">A</p></html>');
        $paper = new Paper();
        $styles = new Stylesheet($document, $paper);
        $paragraph = $document->querySelector('p');
        self::assertNotNull($paragraph);
        $style = $styles->properties($paragraph, $paper);
        self::assertSame(Font::TimesBold, $style['font']->face);
        self::assertSame(32, $style['font']->lineHeightPx);
        self::assertArrayNotHasKey('font-family', $style);
        self::assertArrayNotHasKey('font-weight', $style);
    }

    public function testRootUnitsInIndentationAndSpacingKeepTheirValuesAcrossSizeChanges(): void
    {
        $css = 'html {font-size:20px;line-height:30px} section {font-size:10px;line-height:12px;'
            .'text-indent:1rem;word-spacing:0.1rlh;letter-spacing:-0.1em} p {font-size:15px}';
        $pages = $this->pages('<section><p>A B</p></section>', $css, '@page {size:200px 100px;margin:0}');
        $line = $pages[0][0];
        self::assertSame(15, $line->fontSizePx);
        self::assertSame(20, $line->leftPx);
        self::assertSame(3.0, $line->wordSpacingPx);
        self::assertSame(-1.0, $line->letterSpacingPx);
    }

    public function testRootUnitsAndTheCascadeAreIndependentOfParentAndSiblingSizes(): void
    {
        $html = '<style>html {font-size:20px;line-height:30px} body {font-size:80%} section {font-size:150%}'
            .'#a {font-size:1rch !important; line-height:1rlh} footer {font-size:1ric}'
            .'article {font-size:1rem; line-height:normal}</style><section>A'
            .'<h4 id="a" style="font-size:18px">Stock</h4>B<article>Text</article></section><footer>X</footer>C';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([24, 12, 24, 20, 20, 16], array_column($pages[0], 'fontSizePx'));
        self::assertStringContainsString('/XYZ 36.00 727.50 null', Pdf::html($html)->output());
    }

    public function testRewrappingOnAWiderSheetUsesTheParagraphsOwnMetrics(): void
    {
        $body = '<h1>AB</h1><p>012345678901234567890123456789</p><footer>X</footer>';
        $css = 'body {line-height:1.5} h1 {font-size:20px} p {font-size:10px} footer {font-size:12px}';
        $pages = $this->pages($body, $css, '@page {size:120px 60px;margin:0} @page :first {size:60px 45px}');
        self::assertSame([
            [['AB', 0, 21], ['0123456789', 0, 40]],
            [['01234567890123456789', 0, 10], ['X', 0, 28]],
        ], $this->lines($pages));
    }

    public function testCoverBreakInsideARewrappedLineLeavesTheParagraphPaddingOnTheCover(): void
    {
        $body = 'H<p>abcdefghijklmnop</p><div style="page:End;height:60px">X</div>';
        $css = 'p {font-size:10px;line-height:15px;padding-top:6px}';
        $rules = '@page {size:36px 30px;margin:0} @page :first {size:18px 86px} @page End:left {height:60px}';
        self::assertSame([
            [['H', 0, 14], ['abc', 0, 36]],
            [['defghi', 0, 10], ['jklmno', 0, 25]],
            [['p', 0, 10]],
            [['X', 0, 14]],
        ], $this->lines($this->pages($body, $css, $rules)));
    }

    public function testAvoidanceKeepsMixedLineHeightsTogetherOnTheNextSheet(): void
    {
        $this->assertPdfPages('@page {size:120px 60px;margin:0} @page :first {width:60px}'
            .'section {font-size:20px;line-height:1.5;break-inside:avoid} p {font-size:50%}',
            'A<section><h1>BC</h1><p>D<br>E</p></section>', ['A', 'BCDE']);
    }

    public function testFixedHeightAndLineHeightUseTheBlocksOwnSize(): void
    {
        $body = '<section><p>A<br>B</p></section>C';
        $css = 'section {font-size:20px;line-height:1.5;height:1lh} p {font-size:50%}';
        $this->assertPdfPages('@page {size:120px 50px;margin:0}'.$css, $body, ['ABC']);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.str_replace('height:1lh', 'height:29px', $css).'</style>'.$body);
    }

    #[TestWith(['<span style="font-size:12px">X</span>'])]
    #[TestWith(['<br style="line-height:normal">'])]
    #[TestWith(['<p style="font-size:1.5px">A</p>'])]
    #[TestWith(['<section style="font-size:15px;line-height:1.5">A</section>'])]
    #[TestWith(['<body style="line-height:1.5"><p style="font-size:15px">A</p>'])]
    #[TestWith(['<h1 style="font-size:20px;width:11px">A</h1>'])]
    #[TestWith(['<p style="font-size:20px;line-height:1000px">A</p>'])]
    #[TestWith(['<body style="font-size:20px"><article style="font-size:1000em">A</article>'])]
    public function testInvalidMetricsOrUnsupportedElementsFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
