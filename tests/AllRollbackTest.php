<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class AllRollbackTest extends TestCase
{
    private static function assertStyles(string $reference, string $css, string $body = '<p id=t>A</p>'): void
    {
        self::assertSame(Pdf::html('<style>'.$reference.'</style>'.$body)->output(),
            Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    #[TestWith(['all:revert-layer'])]
    #[TestWith(['ALL:r\65 vert-layer'])]
    #[TestWith(['all:var(--missing,revert-layer)'])]
    public function testAllRestoresEarlierStylesForEveryProperty(string $reset): void
    {
        $base = '#t{width:100px;height:100px;background-color:green}';
        $css = '@layer{'.$base.'}@layer{#t{width:200px;height:200px;background-color:red}#t{'.$reset.'}}';
        self::assertStyles($base, $css, '<div id=t></div>');
    }

    #[TestWith(['p{color:red;all:revert;color:green}'])]
    #[TestWith(['#t{all:revert;color:green}p{color:red}'])]
    #[TestWith(['#t{color:green}p{all:revert}'])]
    #[TestWith(['@layer{p{color:green}}#t{all:revert-layer}p{color:red}'])]
    #[TestWith(['@layer{p{color:green}}p{color:red;all:revert;all:revert-layer}'])]
    #[TestWith(['p{all:revert}</style><style>p{color:green}'])]
    public function testAllRespectsSpecificityAndSourceOrder(string $css): void
    {
        self::assertStyles('p{color:green}', $css);
    }

    public function testAllPreservesCustomPropertiesAndDirection(): void
    {
        $css = 'p{--ink:green;direction:ltr;writing-mode:horizontal-tb;all:revert;color:var(--ink)}';
        self::assertStyles('p{color:green}', $css);
        $doc = Markup::parse('<style>'.$css.'</style><p>A</p>');
        $p = $doc->querySelector('p');
        self::assertNotNull($p);
        $paper = new Paper();
        $style = (new Stylesheet($doc, $paper))->properties($p, $paper);
        self::assertSame('ltr', $style['direction']);
        self::assertArrayNotHasKey('writing-mode', $style);
        self::assertArrayNotHasKey('all', $style);
    }

    public function testAllRespectsImportantDeclarations(): void
    {
        self::assertStyles('p{color:green}', 'p{color:green!important;all:revert}');
        self::assertStyles('', '@layer{p{all:revert!important}}#t{color:red!important}');
        self::assertStyles('p{color:green}', '@layer{p{color:green}}@layer{p{all:revert-layer!important}}'
            .'@layer{p{color:red!important}}#t{color:red!important}');
    }

    public function testInlineStylesCanRestoreTheStylesheet(): void
    {
        $base = '<style>p{color:green!important;font-weight:bold}</style>';
        self::assertSame(Pdf::html($base.'<p>A</p>')->output(),
            Pdf::html($base.'<p style="color:red!important;font-weight:normal;all:revert-layer!important">A</p>')->output());
    }

    public function testAllCanRestoreDefaultListMarkersAndNumbering(): void
    {
        $list = '<ol reversed type=I start=8><li>A<li type=a value=6>B</ol>';
        self::assertSame(Pdf::html('<ol><li>A<li>B</ol>')->output(),
            Pdf::html('<style>ol,li{all:revert}</style>'.$list)->output());
        self::assertStyles('', 'ol,li{all:revert-layer}', $list);
        self::assertStyles('', 'li::marker{content:"X";color:red;all:revert}', $list);
    }

    public function testAllResetsOnlyTheSelectedPseudoElement(): void
    {
        $base = 'p{color:green}p::after{content:"B"}';
        self::assertStyles($base, $base.'p::before{display:block;width:20px;content:"X";all:revert}');
        self::assertStyles('', 'span{display:block;width:20px;all:revert}', '<p><span>A</span></p>');
    }

    public function testPageResetsDoNotAffectMarginBoxes(): void
    {
        self::assertStyles('@page{@top-left{content:"A"}}', '@page{margin:24px;size:240px 160px;@top-left{content:"A"}all:revert}');
        self::assertStyles('@page{margin:30px}', '@page{margin:30px;@top-left{content:"X";all:revert}}');
        $base = '@page{margin:36px;@top-left{content:"A";color:green}}';
        self::assertStyles($base, '@layer{'.$base.'}@page:first{@top-left{content:"B";color:red;all:var(--x,revert-layer)}}');
        self::assertStyles('@page{size:250px 160px}', '@page{size:250px 160px;margin:0}@media(min-width:100px){@page{all:revert}}');
    }

    public function testNamedPagesCanRollBackGeneralRules(): void
    {
        $base = '@page{size:240px 180px;margin:30px;border:solid 2px green}';
        $print = '@page{size:320px 180px;margin:40px;border:none}@page Report:first{all:revert-layer}';
        $reference = '@page{size:320px 180px;margin:40px}@page Report:first{size:240px 180px;margin:30px;border:solid 2px green}';
        self::assertStyles($reference, '@layer{'.$base.'}@layer{'.$print.'}',
            '<div style="page:Report"><p>A</p><p style="break-before:page">B</p></div>');
    }

    #[TestWith(['p{all:red}'])]
    #[TestWith(['p{all:revert red}'])]
    #[TestWith(['p{all:var(--missing,red)}'])]
    #[TestWith(['p{all:initial}'])]
    #[TestWith(['p{all:unset}'])]
    #[TestWith(['p{all:inherit}'])]
    #[TestWith(['span{display:block;width:20px;all:revert;margin-left:2px}'])]
    #[TestWith(['p::before{display:block;width:20px;all:revert;margin-left:2px}'])]
    public function testAllRejectsUnsupportedValues(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }

    public function testFeatureQueriesCheckTheValueOfAll(): void
    {
        self::assertStyles('p{color:green}', '@supports (all:revert) and (all:revert-layer){p{color:green}}'
            .'@supports (all:initial){p{color:red}}');
    }

    public function testAllRollsBackShorthandsOneLonghandAtATime(): void
    {
        self::assertStyles('p{margin-left:12px;font-weight:bold}', 'p{margin:4px;font:italic 24px serif;'
            .'margin-left:12px!important;all:revert;font-weight:bold}');
    }

    public function testAllCanRevealAnotherRollback(): void
    {
        self::assertStyles('', '@layer{p{color:red}}@layer{p{all:revert}}p{color:revert-layer}');
        self::assertStyles('p{color:green}', '@layer{p{color:green}}@layer{p{color:red;all:revert-layer}}p{all:revert-layer}');
    }

    public function testAllCanResetElementsWithNoOtherStyles(): void
    {
        self::assertStyles('', '*{all:revert}', '<p>A <strong>B</strong><br>C</p>');
    }
}
