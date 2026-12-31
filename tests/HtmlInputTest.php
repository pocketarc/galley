<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class HtmlInputTest extends TestCase
{
    public function testMarkedDocumentWithTypedStylesheetsMatchesPlainHtml(): void
    {
        $path = __DIR__.'/../proof/fixtures/html-input-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertStringStartsWith("\xef\xbb\xbf<!doctype", $html);
        $pdf = Pdf::html($html);
        self::assertSame(260, $pdf->papers[0]->widthPx);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testSearchClosesAnOpenParagraphAfterALeadingMark(): void
    {
        $css = '<style type="text/css">p + search {color:navy}</style>';
        $html = "\u{feff}".$css.'<p>A<search>B</search>';
        $reference = '<p>A</p><search style="color:navy">B</search>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith([''])]
    #[TestWith(['Plain text'])]
    #[TestWith(['<h2>Title</h2>'])]
    #[TestWith(['<!doctype html><meta name=author content="Ada Reed"><title>Report</title><p>Body</p>'])]
    #[TestWith(['<!-- Comment --><html lang="nl"><head><title>Report</title></head><body>Text</body></html>'])]
    #[TestWith(['<style>@page {size:240px 320px;margin:0} body {white-space:pre}</style>  Text'])]
    public function testOneLeadingMarkLeavesTheDocumentUnchanged(string $source): void
    {
        self::assertSame(Pdf::html($source)->output(), Pdf::html("\u{feff}".$source)->output());
    }

    #[TestWith(["\u{feff}\u{feff}Text"])]
    #[TestWith([" \u{feff}Text"])]
    #[TestWith(["<p>A\u{feff}B</p>"])]
    #[TestWith(['&#xfeff;Text'])]
    #[TestWith(["\u{feff}<p hidden=until-found>X</p>"])]
    #[TestWith(["\u{feff}<p>Bad\0text</p>"])]
    public function testOtherMarksAndInvalidMarkupStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    #[TestWith(['type'])]
    #[TestWith(['type=""'])]
    #[TestWith(['TYPE=text/css'])]
    #[TestWith(['type="Text/CsS"'])]
    #[TestWith(['type="text&#x2f;css"'])]
    #[TestWith(['type="text&sol;css"'])]
    public function testStyleTypeUsesTheDecodedHtmlValue(string $attribute): void
    {
        $css = '<style '.$attribute.' media="screen">p {color:red}</style>'
            .'<style media="print" '.$attribute.'>p {color:green}</style>';
        self::assertSame(Pdf::html('<p style="color:green">Text</p>')->output(), Pdf::html($css.'<p>Text</p>')->output());
    }

    public function testTheTypeAttributeIsAvailableToSelectors(): void
    {
        $html = <<<'HTML'
            <style type="TEXT/CSS">
              html:has(head > style[type="text/css"]) p {color:navy}
              html:has(head > style[type="text/css" s]) p {color:red}
            </style>
            <p>Text</p>
            HTML;
        self::assertSame(Pdf::html('<p style="color:navy">Text</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['<style type="text/plain">p {color:red}</style>'])]
    #[TestWith(['<style media="screen" type="text/css; charset=utf-8"></style>'])]
    #[TestWith(['<style type=" text/css"></style>'])]
    #[TestWith(['<style type="text/css "></style>'])]
    #[TestWith(['<style type="&#32;"></style>'])]
    #[TestWith(['<style type="text/css" TYPE=""></style>'])]
    #[TestWith(['<style type=text/css media=screen>p {display:grid}</style>'])]
    #[TestWith(['<p type="text/css">Text</p>'])]
    public function testStyleTypeDoesNotRelaxMarkupOrCssChecks(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
