<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Pdf;

final class NoscriptTest extends PaginationTestCase
{
    public function testUpstreamPrintFallback(): void
    {
        $base = __DIR__.'/../proof/wpt/css/mediaqueries/scripting-print-noscript';
        $input = file_get_contents($base.'.html');
        $reference = file_get_contents($base.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $expected = Pdf::html('Script is disabled', font: Font::TimesRoman)->output();
        self::assertSame($expected, Pdf::html($input, font: Font::TimesRoman)->output());
        self::assertSame($expected, Pdf::html($reference, font: Font::TimesRoman)->output());
    }

    public function testInlineFallbackKeepsFormattingAndLanguage(): void
    {
        $body = '<p>Order <noscript lang="en" style="color:green"><strong>Paid</strong></noscript></p>';
        $expected = str_replace('noscript', 'span', $body);
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($body)->output());
    }

    public function testFallbackBlocksCanStartANewPage(): void
    {
        $css = 'noscript {display:block; break-before:page}';
        $this->assertPdfPages($css, '<p>Order</p><noscript><p>Fees</p><p>Total</p></noscript>', ['Order', 'FeesTotal']);
        $this->assertPdfPages('', '<body><noscript><p>Order</p><p style="break-before:page">Paid</p></noscript>', ['Order', 'Paid']);
    }

    public function testHeadFallbackStylesAndMetadataKeepDocumentOrder(): void
    {
        $head = '<head><meta name=author content="A"><noscript><meta name=author content="B">'
            .'<style>p{color:green}</style></noscript><meta name=author content="C"></head>';
        $body = '<body><p>Order</p></body>';
        $plain = str_replace(['<noscript>', '</noscript>'], '', $head);
        $pdf = Pdf::html($head.$body)->output();
        self::assertSame(Pdf::html($plain.$body)->output(), $pdf);
        self::assertStringContainsString('/Author <'.bin2hex('A, B, C').'>', $pdf);
        self::assertStringContainsString('0.000000 0.501961 0.000000 rg', $pdf);
    }

    public function testFallbackMetadataCanSupplyPageMargins(): void
    {
        $head = '<head><noscript><meta name=author content="A"></noscript></head>';
        $css = '<style>head noscript meta {string-set: Name attr(content)}'
            .'@page {@top-center {content:string(Name)}} </style>';
        $reference = '<style>@page {@top-center {content:"A"}}</style>';
        self::assertSame(Pdf::html($head.$reference.'Order')->output(), Pdf::html($head.$css.'Order')->output());
    }

    public function testBodyMetadataStaysOutOfTheDocumentProperties(): void
    {
        $body = '<body><noscript><meta name=author content="B">Order</noscript>';
        self::assertSame(Pdf::html('Order')->output(), Pdf::html($body)->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>meta{string-set: Name attr(content)}</style>'.$body);
    }

    #[TestWith(['<script></script>'])]
    #[TestWith(['<img>'])]
    #[TestWith(['<a onclick="">X</a>'])]
    #[TestWith(['<link rel=stylesheet href="/a.css">'])]
    public function testFallbackContentStillRequiresSupportedMarkup(string $markup): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<body><noscript hidden>'.$markup.'</noscript>');
    }

    public function testPrintedFallbackMatchesTheReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/noscript-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/noscript-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testScriptingQueriesUseThePrintDefaults(): void
    {
        $rules = '@media print and (scripting: none){p{color:green}}'
            .'@media (scripting: enabled), (scripting: initial-only), (scripting){p{display:none}}';
        $expected = Pdf::html('<p style="color:green">Order</p>')->output();
        self::assertSame($expected, Pdf::html('<style>'.$rules.'</style><p>Order</p>')->output());
    }

    public function testHiddenFallbackDoesNotTakeUpSpace(): void
    {
        $body = '<p>Order<noscript hidden>Fees</noscript></p><noscript hidden><p>Total</p></noscript>';
        self::assertSame(Pdf::html('<p>Order</p>')->output(), Pdf::html($body)->output());
    }
}
