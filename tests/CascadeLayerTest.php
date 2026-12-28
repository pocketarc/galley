<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class CascadeLayerTest extends TestCase
{
    private const string TARGET = '<p id=t>A</p>';

    private static function assertGreen(string $css, string $body = self::TARGET): void
    {
        self::assertSame(Pdf::html('<p style="color:green">A</p>')->output(), Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    #[TestWith(['@layer a,b;@layer b{p{color:green}}@layer a{#t{color:red}}'])]
    #[TestWith(['p{color:green}@layer a{#t{color:red}}'])]
    #[TestWith(['@layer a{p{color:green}@layer b{#t{color:red}}}'])]
    #[TestWith(['@layer a{#t{color:green}}@layer a{p{color:red}}'])]
    #[TestWith(['@layer a{p{color:red}}@layer a{p{color:green}}'])]
    #[TestWith(['@layer{#t{color:red}}@layer{p{color:green}}'])]
    #[TestWith(['@layer a.b,c,a.d;@layer c{p{color:green}}@layer a.d{#t{color:red}}'])]
    #[TestWith(['@layer b.a{p{color:green}}@layer b.b{p{color:green}}@layer b.a{p{color:red}}'])]
    public function testLayerOrderTakesPrecedenceOverSpecificity(string $css): void
    {
        self::assertGreen($css);
    }

    #[TestWith(['@layer a,b;@layer b{#t{color:red!important}}@layer a{p{color:green!important}}'])]
    #[TestWith(['@layer{p{color:green!important}}@layer{#t{color:red!important}}#t{color:red!important}'])]
    #[TestWith(['@layer a{#t{color:red!important}@layer b{p{color:green!important}}}'])]
    #[TestWith(['@layer a{p{color:green!important}}#t{color:red}'])]
    public function testImportantDeclarationsReverseLayerOrder(string $css): void
    {
        self::assertGreen($css);
    }

    public function testInlineStylesWinAtEqualImportance(): void
    {
        self::assertGreen('@layer a{#t{color:red}}#t{color:red}', '<p id=t style="color:green">A</p>');
        self::assertGreen('@layer a{#t{color:red!important}}', '<p id=t style="color:green!important">A</p>');
        self::assertGreen('@layer a{p{color:green!important}}', '<p id=t style="color:red">A</p>');
    }

    #[TestWith(['@layer a,A;@layer A{p{color:green}}@layer a{#t{color:red}}'])]
    #[TestWith(['@l\61 yer a,b;@LAYER b{p{color:green}}@layer \61 {#t{color:red}}'])]
    #[TestWith(['@layer a.b, a\.b;@layer a\.b{p{color:green}}@layer a{#t{color:red}}'])]
    #[TestWith(['@layer a\,b,c;@layer c{p{color:green}}@layer a\,b{#t{color:red}}'])]
    #[TestWith(['@layer a/**/./**/b,a.c;@layer a.c{p{color:green}}@layer a.b{#t{color:red}}'])]
    #[TestWith(['@layer default,none;@layer none{p{color:green}}@layer default{#t{color:red}}'])]
    #[TestWith(['@layer \30 {#t{color:red}}@layer{p{color:green}}'])]
    public function testLayerNamesRetainTheirCaseAndEscapedPunctuation(string $css): void
    {
        self::assertGreen($css);
    }

    public function testOnlyMatchingConditionsSetTheOrder(): void
    {
        $css = '@media(max-width:300px){@layer b,a;}@media(min-width:500px){@layer a,b;}'
            .'@layer a{p{color:red}}@layer b{p{color:green}}';
        foreach ([300 => 'red', 500 => 'green'] as $width => $color) {
            $paper = new Paper($width, 160, 0);
            self::assertSame(Pdf::html('<p style="color:'.$color.'">A</p>', $paper)->output(),
                Pdf::html('<style>'.$css.'</style>'.self::TARGET, $paper)->output());
        }
        self::assertGreen('@supports (display:grid){@layer b,a;}@media screen{@layer b{}}'
            .'@supports at-rule(@layer){@layer a,b;@layer b{@media print{p{color:green}}}}@layer a{#t{color:red}}');
        self::assertGreen('@layer a,b;@layer b{@supports (color:green){#t{color:red}}}p{color:green}');
    }

    public function testLayerOrderAppliesToPagesAndMarginBoxes(): void
    {
        $css = '@layer base,print;@layer print{@page{size:160px 100px;margin:24px;@top-left{content:"A"}}}'
            .'@layer base{@page:first{size:200px 120px;@top-left{content:"B"}}}';
        $plain = '@page{size:160px 100px;margin:24px;@top-left{content:"A"}}';
        $body = '<p>A</p><p style="break-before:page">B</p>';
        self::assertSame(Pdf::html('<style>'.$plain.'</style>'.$body)->output(), Pdf::html('<style>'.$css.'</style>'.$body)->output());
        $pdf = Pdf::html('<style>@layer a{@page{size:200px 100px!important;margin:0}}'
            .'@page:first{size:120px 120px!important}</style>A');
        self::assertSame(200, $pdf->paper->widthPx);
    }

    #[TestWith(['@layer a,b;@layer b{%s}@layer a{%s}'])]
    #[TestWith(['%s@layer{%s}'])]
    #[TestWith(['@layer a{%s}</style><style>@layer a.b{%s}'])]
    public function testTheWinningLayerSuppliesTheWholeCounterStyle(string $template): void
    {
        $css = 'p::before{content:counter(n,step)}'.sprintf($template,
            '@counter-style step{system:cyclic;symbols:"0000"}', '@counter-style step{system:cyclic;symbols:"000"}');
        self::assertSame(Pdf::html('<p>0000A</p>')->output(), Pdf::html('<style>'.$css.'</style>'.self::TARGET)->output());
    }

    #[TestWith(['@layer;'])]
    #[TestWith(['@layer 123{}'])]
    #[TestWith(['@layer foo.123{}'])]
    #[TestWith(['@layer -{}'])]
    #[TestWith(['@layer a,b{}'])]
    #[TestWith(['@layer a,,b;'])]
    #[TestWith(['@layer a,;'])]
    #[TestWith(['@layer a. b;'])]
    #[TestWith(['@layer a .b;'])]
    #[TestWith(['@layer .b;'])]
    #[TestWith(['@layer "a"{}'])]
    #[TestWith(['@layer a..b{}'])]
    #[TestWith(['@layer a.INHERIT;'])]
    #[TestWith(['@layer r\65 vert-layer{}'])]
    #[TestWith(['@media screen{@layer unset{}}'])]
    #[TestWith(['@layer a{p{color:red}'])]
    #[TestWith(['@layer a.a p{color:red}}'])]
    public function testInvalidLayerRulesAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style>'.self::TARGET);
    }

    public function testLayeredStylesMatchThePrintedReference(): void
    {
        $print = file_get_contents(__DIR__.'/../proof/fixtures/cascade-layers-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/cascade-layers-ref.html');
        self::assertIsString($print);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($print)->output());
    }

    public function testNestedLayersKeepTheirParentOrderAcrossStylesheets(): void
    {
        self::assertGreen('@layer a{ @layer a{#t{color:red}} }@layer b.a{p{color:green}}'
            .'</style><style>@layer a.a{#t{color:red}}');
        self::assertGreen('@layer base, print;</style><style media=screen>@layer print.beta;'
            .'</style><style>@layer print.alpha{#t{color:red}}@layer print.beta{p{color:green}}');
    }

    public function testLayeredVariablesAndGeneratedContentFollowTheCascade(): void
    {
        $css = '@layer a,b;@layer b{p{--tone:green}p::before{content:"B"}}'
            .'@layer a{#t{--tone:red}#t::before{content:"X"}}p{color:var(--tone)}';
        self::assertSame(Pdf::html('<p style="color:green">BA</p>')->output(),
            Pdf::html('<style>'.$css.'</style>'.self::TARGET)->output());
    }

    public function testDeepNestingDoesNotRequireRecursiveParsing(): void
    {
        self::assertGreen(str_repeat('@layer{', 2048).'p{color:green}'.str_repeat('}', 2048));
    }
}
