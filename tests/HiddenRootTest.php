<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\PageOrientation;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class HiddenRootTest extends TestCase
{
    #[TestWith(['root-element-display-none-print.html'])]
    #[TestWith(['reference/blank-print-ref.html'])]
    public function testHiddenRootAndItsUpstreamReferenceEachProduceOneBlankSheet(string $file): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/blank/'.$file);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertCount(1, $pdf->papers);
        self::assertSame([480, 288], [$pdf->paper->widthPx, $pdf->paper->heightPx]);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertSame([''], $streams[1]);
    }

    #[TestWith(['<html hidden lang="en">'])]
    #[TestWith(['<html lang="en" style="display:none">'])]
    #[TestWith(['<html lang="en"><style>@media print { :root { --mode:none; display:var(--mode) } }</style>'])]
    public function testHidingTheRootPreservesSheetGeometryAndMetadata(string $root): void
    {
        $html = $root.'<title>Order</title><style>html {page:Draft; background:yellow} @page Draft {size:1px}'
            .'@page :first {size:300px 180px; margin:36px; border:6px solid red; outline:solid; background:navy;'
            .'page-orientation:rotate-right; visibility:visible; @top-left {content:"Title"; background:lime}'
            .'@bottom-center {visibility:visible; content:counter(page,upper-roman)}}'
            .'</style><body style="display:block"><h1>North</h1></body>';
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame([300, 180, 42], [$pdf->paper->widthPx, $pdf->paper->heightPx, $pdf->paper->printableLeftPx]);
        self::assertSame(PageOrientation::RotateRight, $pdf->paper->orientation);
        $bytes = $pdf->output();
        self::assertStringContainsString('/Title <'.bin2hex('Order').'>', $bytes);
        self::assertStringContainsString('/Lang (en)', $bytes);
        self::assertStringContainsString("/Length 0 >>\nstream\nendstream", $bytes);
        foreach (['/PageLabels', '/Outlines', '/Type /Pagination', '/MCID '] as $entry) {
            self::assertStringNotContainsString($entry, $bytes);
        }
    }

    public function testHidingTheBodyPreservesThePageBackgroundAndRunningLabels(): void
    {
        $html = '<style>html {background:yellow} @page {border:solid red; background:navy; outline:solid blue;'
            .'@bottom-center {content:counter(page, upper-roman)}} body {display:none}</style><h1>North</h1>';
        $actual = Pdf::html($html)->output();
        $empty = str_replace(['body {display:none}', '<h1>North</h1>'], '', $html);
        self::assertSame(Pdf::html($empty)->output(), $actual);
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /R >>]', $actual);
        self::assertStringContainsString('<49> Tj', $actual);
        self::assertStringContainsString('1.000000 1.000000 0.000000 rg', $actual);
    }

    public function testPrintStylesCanRestoreTheRootAndPageDecorations(): void
    {
        $html = '<style>@page {background:yellow; @top-center {content:"Title"}}'
            .'@media print {html {display:block}}</style><p>Text</p>';
        $expected = Pdf::html($html)->output();
        self::assertSame($expected, Pdf::html('<html hidden>'.$html)->output());
        self::assertSame($expected, Pdf::html('<style>html {display:none}</style>'.$html)->output());
        self::assertStringContainsString('<'.bin2hex('Text').'> Tj', $expected);
        self::assertStringContainsString('<'.bin2hex('Title').'> Tj', $expected);
    }

    public function testHiddenRootSkipsMarginBoxLayoutAndPreservesPrinterMarks(): void
    {
        $html = '<style>@page {size:300px 180px; margin:24px; bleed:4px; marks:crop cross;'
            .'@top-left {content:"Draft"; width:1px}} html {display:none}</style>Text';
        $bytes = Pdf::html($html)->output();
        self::assertSame(Pdf::html('<style>@page {size:300px 180px; margin:24px; bleed:4px; marks:crop cross}</style>')->output(), $bytes);
        self::assertStringContainsString('/Registration CS', $bytes);
    }

    public function testGalleyRejectsUnsupportedCssEvenWhenTheRootIsHidden(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('margin box');
        Pdf::html('<html hidden><style>@page {@top-left {visibility:none}}</style>');
    }
}
