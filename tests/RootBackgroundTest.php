<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\PdfWriter;

final class RootBackgroundTest extends PaginationTestCase
{
    private const string PAGE = '@page {size:160px 100px;margin:10px;background:blue}';
    private const string BLUE = "0.000000 0.000000 1.000000 rg\n";
    private const string RED = "1.000000 0.000000 0.000000 rg\n";
    private const string LIME = "0.000000 1.000000 0.000000 rg\n";
    private const string CANVAS = self::RED.'7.50 7.50 105.00 60.00 re f';

    public function testRootBackgroundFillsTheCanvasBetweenThePageAndBodyBackgrounds(): void
    {
        $html = '<style>'.self::PAGE.'html {background:red} body {background:lime;width:80px}</style>Orders';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString(self::BLUE."0.00 0.00 120.00 75.00 re f\nQ\nEMC\n/Artifact BMC\nq\n"
            .self::CANVAS."\nQ\nEMC\n/Artifact BMC\nq\n".self::LIME.'7.50 52.50 60.00 15.00 re f', $bytes);
        self::assertSame(3, substr_count($bytes, ' re f'));
    }

    #[TestWith(['border-box', '7.50 7.50 105.00 60.00'])]
    #[TestWith(['padding-box', '13.50 12.00 96.00 54.00'])]
    #[TestWith(['content-box', '21.00 18.00 84.00 45.00'])]
    public function testCanvasClippingUsesThePageBox(string $clip, string $rectangle): void
    {
        $css = self::PAGE.'@page {border:solid transparent;border-width:2px 4px 6px 8px;padding:4px 6px 8px 10px}';
        foreach (['html', 'body'] as $tag) {
            $html = '<style>'.$css.$tag.' {background:red '.$clip.';padding:3px;width:80px}</style>A';
            $bytes = Pdf::html($html)->output();
            self::assertStringContainsString(self::RED.$rectangle.' re f', $bytes);
            self::assertSame(2, substr_count($bytes, ' re f'));
        }
    }

    #[TestWith(['padding:4px'])]
    #[TestWith(['width:80px;margin:6px'])]
    #[TestWith(['contain:paint'])]
    #[TestWith(['border:2px solid transparent'])]
    public function testTranslucentRootBackgroundIsPaintedOnceEvenWhenTheRootHasItsOwnBox(string $box): void
    {
        $html = '<style>'.self::PAGE.'html {background:#ff000080;'.$box.'} body {background:lime}</style>A';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A80 gs'));
        self::assertStringContainsString(self::CANVAS, $bytes);
        self::assertSame(3, substr_count($bytes, ' re f'));
    }

    #[TestWith(['transparent'])]
    #[TestWith(['#f000'])]
    #[TestWith(['none'])]
    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['inherit'])]
    #[TestWith(['revert'])]
    #[TestWith(['var(--missing)'])]
    #[TestWith(['rgb(0 0 0 / calc(.5 + sign(1em - 10px) * .5))'])]
    public function testCanvasUsesTheBodyBackgroundColorAndClipWhenTheRootIsTransparent(string $color): void
    {
        $html = '<style>'.self::PAGE.'@page {padding:4px}html {font-size:9px;background:lime;background:'.$color
            .';background-clip:border-box}body {color:red;background:currentColor content-box}</style>A';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString(self::RED.'10.50 10.50 99.00 54.00 re f', $bytes);
        self::assertSame(2, substr_count($bytes, ' re f'));
    }

    #[TestWith(['style'])]
    #[TestWith(['layout'])]
    #[TestWith(['paint'])]
    #[TestWith(['content'])]
    #[TestWith(['inline-size'])]
    public function testCanvasUsesTheRootBackgroundWithContainment(string $contain): void
    {
        foreach (['html', 'body'] as $tag) {
            $html = '<style>'.self::PAGE.'html {background:red}body {background:lime}'
                .$tag.' {contain:'.$contain.'}</style>A';
            $bytes = Pdf::html($html)->output();
            self::assertStringContainsString(self::CANVAS, $bytes);
            self::assertStringContainsString(self::LIME.'7.50 52.50 105.00 15.00 re f', $bytes);
        }
    }

    #[TestWith(['html {display:none;background:red}body {background:lime}', false, 0])]
    #[TestWith(['html {background:red}body {display:none;background:lime}', true, 2])]
    #[TestWith(['html {background:transparent}body {display:none;background:red}', false, 1])]
    #[TestWith(['html {background:red}', true, 2])]
    public function testCanvasUsesBackgroundsOnlyFromVisibleElements(string $css, bool $visible, int $fills): void
    {
        $bytes = Pdf::html('<style>'.self::PAGE.$css.'</style>')->output();
        self::assertSame($visible, str_contains($bytes, self::CANVAS));
        self::assertSame($fills, substr_count($bytes, ' re f'));
    }

    public function testCanvasClippingUsesEachSheetsPageGeometry(): void
    {
        $html = '<style>'.self::PAGE.'@page Report {size:200px 120px;margin:12px;padding:4px}'
            .'html {background:red content-box}</style>A<p style="page:Report">B</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertStringContainsString(self::CANVAS, $pdf->output());
        self::assertStringContainsString(self::RED.'12.00 12.00 126.00 66.00 re f', $pdf->output());
    }

    public function testCanvasEndsAtTheTrimEdge(): void
    {
        $html = '<style>'.self::PAGE.'@page {margin:0;bleed:4px}html {background:red}</style>';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString(self::BLUE.'-3.00 -3.00 126.00 81.00 re f', $bytes);
        self::assertStringContainsString(self::RED.'0.00 0.00 120.00 75.00 re f', $bytes);
    }

    public function testBodyAndPageCanInheritTheRootBackground(): void
    {
        $html = '<style>'.self::PAGE.'@page {background:inherit;color:blue;padding:4px}'
            .'html {background:currentColor content-box;color:red;padding:2px}'
            .'body {background:inherit;color:lime;padding:2px}</style>A';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString(self::BLUE.'0.00 0.00 120.00 75.00 re f', $bytes);
        self::assertStringContainsString(self::RED.'10.50 10.50 99.00 54.00 re f', $bytes);
        self::assertStringContainsString(self::LIME.'13.50 46.50 93.00 15.00 re f', $bytes);
    }

    public function testPageDoesNotInheritTheBodyBackgroundPropagatedToTheCanvas(): void
    {
        $html = '<style>'.self::PAGE.'@page {background:inherit}body {background:red}</style>A';
        $flow = Flow::read($html, new Paper());
        self::assertNull($flow->pageBackgroundFor('', 0));
        self::assertSame('ff0000', $flow->background);
    }

    #[TestWith([':root {--fill:red;background:var(--fill)}'])]
    #[TestWith(['html {background-color:red!important;background:transparent}'])]
    #[TestWith(['html {color:red;background:currentColor}body {color:blue}'])]
    #[TestWith(['@layer base {html {background:red}}html {background:revert-layer}'])]
    #[TestWith(['html {background:red}@media screen {html {background:transparent}}'])]
    #[TestWith(['html {font-size:11px;background:rgb(calc(255 * sign(1em - 10px)) 0 0)}'])]
    public function testCanvasUsesTheRootBackgroundColorThatWinsTheCascade(string $css): void
    {
        $html = '<style>'.$css.'body {background:lime}</style>A';
        $reference = '<html style="background:red"><style>'.$css.'body {background:lime}</style>A';
        self::assertSame('ff0000', Flow::read($html, new Paper())->background);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testCanvasBackgroundsDoNotAffectDocumentFlow(): void
    {
        $body = '<p>Orders<br>Fees<br>A<br>B</p>';
        $pages = $this->pages($body, 'html {background:red content-box}');
        self::assertSame($this->lines($this->pages($body)), $this->lines($pages));
    }

    public function testRootBackgroundIsPaintedOnBlankSheets(): void
    {
        $html = '<style>'.self::PAGE.'html {background:red}body {background:lime}p {break-before:right}</style>A<p>B</p>';
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertStringContainsString(self::CANVAS, $streams[1][1]);
        self::assertStringNotContainsString(self::LIME, $streams[1][1]);
        self::assertSame(3, substr_count($pdf->output(), self::CANVAS));
    }

    public function testCanvasBackgroundIsPaintedBeneathThePageBorder(): void
    {
        $html = '<style>'.self::PAGE.'@page {border:2px solid lime}html {background:red}</style>A';
        self::assertStringContainsString(self::CANVAS."\nQ\nEMC\n/Artifact BMC\nq\n".self::LIME, Pdf::html($html)->output());
    }

    #[TestWith(['html'])]
    #[TestWith(['body'])]
    public function testCanvasBackgroundIsPaintedAfterLayoutWithoutAvoidance(string $tag): void
    {
        $html = '<style>'.self::PAGE.'@page {padding:4px}'.$tag.' {background:red content-box;padding:4px}'
            .'p {break-inside:avoid}</style><p>A</p>';
        $flow = Flow::read($html, new Paper())->withoutAvoidance();
        self::assertNotNull($flow);
        self::assertSame(Pdf::html($html)->output(), PdfWriter::write(TextLayout::sheets($flow), $flow)[0]);
    }
}
