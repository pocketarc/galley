<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class LayerRollbackTest extends TestCase
{
    private static function assertStyles(string $reference, string $css, string $body = '<p id=t>A</p>'): void
    {
        self::assertSame(Pdf::html('<style>'.$reference.'</style>'.$body)->output(),
            Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    #[TestWith(['@layer{p{color:red;color:revert-layer}}'])]
    #[TestWith(['#t{color:red;color:ReVeRt-LaYeR}'])]
    #[TestWith(['@layer a{p{color:red}}@layer a{#t{color:r\65 vert-layer}}'])]
    #[TestWith(['@layer a.b{p{color:red;color:revert-layer}}@layer a{p{color:revert-layer}}'])]
    #[TestWith(['@layer{p{color:revert-layer}}@layer{p{color:revert-layer}}p{color:revert-layer}'])]
    public function testRollbackSkipsEveryDeclarationInTheCurrentLayer(string $rules): void
    {
        self::assertStyles('p{color:green}', '@layer{p{color:green}}'.$rules);
    }

    public function testImportantRollbackAlsoSkipsLaterLayers(): void
    {
        $css = '@layer{p{color:green}}@layer{p{color:red;color:red!important;color:revert-layer!important}}'
            .'@layer{p{color:red!important}}p{color:red!important}';
        self::assertStyles('p{color:green}', $css);
        self::assertSame(Pdf::html('<p style="color:green">A</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p style="color:red">A</p>')->output());
    }

    #[TestWith(['p{color:green}', 'color:red;color:revert-layer'])]
    #[TestWith(['p{color:green!important}', 'color:revert-layer!important'])]
    #[TestWith(['@layer{p{color:green!important}}p{color:red!important}', 'color:revert-layer!important'])]
    #[TestWith(['@layer{p{color:green}}@layer{p{color:revert-layer!important}}p{color:red}', 'color:revert-layer!important'])]
    #[TestWith(['@layer{p{color:green}}p{color:var(--missing,revert-layer)}', 'color:var(--missing,revert-layer)!important'])]
    public function testInlineRollbackPreservesStylesheetRules(string $css, string $inline): void
    {
        self::assertSame(Pdf::html('<p style="color:green">A</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p style="'.$inline.'">A</p>')->output());
    }

    public function testRollbackCanRestoreTheDefaultElementStyle(): void
    {
        self::assertStyles('', 'p{display:none;display:revert-layer;page:Report;page:revert-layer}'
            .'@page Report{size:400px 400px}strong{font-weight:normal;font-weight:revert-layer}',
            '<p><strong>A</strong></p>');
        self::assertStyles('body{color:green}', 'body{color:green}p{color:red;color:var(--missing,revert-layer)}');
    }

    public function testShorthandsRollBackEachLonghandSeparately(): void
    {
        self::assertStyles('p{font:italic bold 16px serif;margin:1px 2px 3px 8px}',
            '@layer{p{font:italic 16px serif;margin:1px 2px 3px 4px}}'
            .'p{font-weight:bold!important;font:revert-layer;margin-left:8px!important;margin:revert-layer}');
    }

    public function testPageSelectorsShareTheLayerHistory(): void
    {
        $base = '@page{size:240px 180px;margin:20px}@page Report{size:260px 200px;margin:22px}';
        $print = '@page{size:300px 220px;margin:28px}@page Report:first{size:revert-layer;margin:revert-layer}';
        $reference = '@page{size:300px 220px;margin:28px}@page Report:first{size:260px 200px;margin:22px}';
        $body = '<div style="page:Report"><p>A</p><p style="break-before:page">B</p><p style="break-before:page">C</p></div>';
        self::assertStyles($reference, '@layer base{'.$base.'}@layer print{'.$print.'}', $body);
    }

    public function testPageMarginsCanRestoreEarlierContentAndVariables(): void
    {
        $base = '@page{margin:48px;font:16px serif;--title:"A";@top-left{content:var(--title);--title:"B";text-transform:lowercase}}';
        $print = '@page:first{font:revert-layer;@top-left{--title:"C";--title:revert-layer;content:revert-layer;'
            .'text-transform:revert-layer}}';
        self::assertStyles('@page{margin:48px;font:16px serif;@top-left{content:"B";text-transform:lowercase}}', '@layer{'.$base.'}'.$print);
    }

    public function testVariableFallbackCanRequestAnEarlierLayer(): void
    {
        $css = '@layer{p{--x:green;margin:var(--space);padding-left:1px;color:var(--x)}}'
            .'@layer{body{--x:red;--space:1px}p{--x:var(--missing,revert-layer);margin:var(--missing,revert-layer);'
            .'padding-left:var(--missing,revert-layer);color:revert-layer}}';
        self::assertStyles('p{color:green;margin:1px;padding-left:1px}', $css);
        self::assertStyles('p{color:green}', 'body{--x:green}p{--x:var(--missing,revert-layer);color:var(--x)}');
        self::assertStyles('p{color:green}', '@layer{p{--x:initial}}body{--x:red}p{--x:var(--missing,revert-layer);color:var(--x,green)}');
    }

    public function testRollbackCanRevealAnEarlierVariableCycle(): void
    {
        $css = '@layer{p{--a:var(--b);--b:var(--a)}}p{--a:var(--missing,revert-layer);color:var(--b,green)}';
        self::assertStyles('p{color:green}', $css);
        self::assertStyles('p{color:green}', $css.'p{--a:green}');
    }

    public function testOnlyTheWinningDeclarationCanRollBackALayer(): void
    {
        self::assertStyles('p{color:green}', '@layer{p{color:red}}@layer{#t{color:green}p{color:revert-layer}}');
        self::assertStyles('p{color:green}', '@layer{p{color:red}}p{color:revert-layer;color:green}');
    }

    public function testPseudoElementsResolveTheirOwnLayers(): void
    {
        $css = 'li::marker{content:"M"}li::before{content:"B";color:green}li::after{content:"C"}';
        self::assertStyles($css, '@layer{'.$css.'}li::before,li::after,li::marker{content:"X";content:revert-layer}'
            .'li::before{color:revert-layer}', '<ul><li>A</li></ul>');
    }

    #[TestWith(['p{color:revert-layer red}'])]
    #[TestWith(['p{content:revert-layer}'])]
    #[TestWith(['p{unknown:revert-layer}'])]
    #[TestWith(['@page{page:revert-layer}'])]
    #[TestWith(['p::marker{margin:revert-layer}'])]
    #[TestWith(['@layer{p{display:var(--x)}}p{--x:inline;display:revert-layer}'])]
    public function testRollbackKeepsTheOriginalPropertyRestrictions(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>A</p>');
    }

    public function testFeatureQueriesRecognizeLayerRollback(): void
    {
        self::assertStyles('p{color:green}', '@supports (color:revert-layer) and (margin:revert-layer){p{color:green}}');
    }

    public function testLogicalAndPhysicalDeclarationsShareTheSameHistory(): void
    {
        $base = 'p{height:60px;margin-left:12px;background:green}';
        self::assertStyles($base, '@layer{'.$base.'}p{height:40px;block-size:revert-layer;margin-inline-start:revert-layer}');
    }
}
