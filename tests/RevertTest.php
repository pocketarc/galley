<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class RevertTest extends TestCase
{
    private static function assertStyles(string $reference, string $css, string $body = '<p>A</p>'): void
    {
        self::assertSame(Pdf::html('<style>'.$reference.'</style>'.$body)->output(),
            Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    public function testRevertDiscardsEveryAuthorLayerForOneProperty(): void
    {
        self::assertStyles('p{font-weight:bold}', '@layer base{p{color:red;font-weight:bold}}p{color:green;color:ReVeRt}');
        self::assertStyles('', '@layer base{p{color:revert!important}}p{color:red!important}');
        self::assertStyles('p{color:green}', 'p{color:green!important;color:revert}');
        self::assertSame(Pdf::html('<p>A</p>')->output(),
            Pdf::html('<style>p{color:red!important}</style><p style="color:r\65 vert!important">A</p>')->output());
    }

    public function testRevertRestoresTheDefaultStyleOfTheElement(): void
    {
        self::assertStyles('', 'strong{font-weight:normal;font-weight:revert}q{quotes:none;quotes:revert}'
            .'p{font-size:22px;font-size:revert;text-align:right;text-align:revert;word-wrap:break-word;word-wrap:revert}',
            '<p><strong>A</strong> <q>B</q></p>');
        $list = '<ol start=4 reversed type=I><li>A<li value=8 type=a>B</ol>';
        $reset = 'ol{list-style-type:revert;counter-reset:revert}li{list-style-type:revert;counter-set:var(--missing,revert)}';
        self::assertSame(Pdf::html('<ol><li>A<li>B</ol>')->output(), Pdf::html('<style>'.$reset.'</style>'.$list)->output());
        self::assertStyles('', str_replace('revert', 'revert-layer', $reset), $list);
        self::assertSame(Pdf::html('<ol start=4 reversed><li>A<li value=8>B</ol>')->output(),
            Pdf::html('<style>ol,li{list-style:revert}</style>'.$list)->output());
    }

    public function testRevertRestoresInheritedValuesAndCustomProperties(): void
    {
        $css = 'body{--ink:navy;color:green}@layer base{p{--ink:red;color:red}}'
            .'p{--ink:revert;background:var(--ink);color:revert}';
        self::assertStyles('p{color:green;background:navy}', $css);
        self::assertStyles('p{color:green}', 'body{--ink:green}p{--ink:var(--x,revert);color:var(--ink,red)}');
    }

    public function testRevertInAVariableFallbackDiscardsEarlierLayers(): void
    {
        $css = '@layer{body{--x:red;margin:12px;display:none}}'
            .'body{--x:var(--unknown,revert);margin:var(--unknown,revert);display:var(--unknown,revert);color:var(--x,green)}';
        self::assertStyles('body{color:green}', $css);
        self::assertStyles('p{color:green}', '@layer{p{color:red}}p{--x:green;color:var(--x,revert)}');
    }

    public function testShorthandsRespectImportantLonghands(): void
    {
        self::assertStyles('p{margin-left:12px;font-weight:bold}',
            '@layer{p{margin:30px;font:italic 24px serif}}p{margin-left:12px!important;font-weight:bold!important;'
            .'margin:revert;font:var(--missing,revert)}');
    }

    public function testRevertRestoresPageAndMarginBoxDefaults(): void
    {
        $css = '@layer{@page{size:400px 200px;margin:32px;counter-reset:page 9;@top-left{content:"A";color:red}}}'
            .'@page:first{size:revert;margin:revert;counter-reset:revert;counter-set:revert;@top-left{color:revert}}';
        self::assertStyles('@page{@top-left{content:"A"}}', $css);
        self::assertStyles('', $css.'@page{@top-left{content:var(--missing,revert)}}');
    }

    public function testRevertRemovesGeneratedContent(): void
    {
        self::assertStyles('', '@layer{p::before, p::after{content:"X"}}p::before, p::after{content:revert}');
        self::assertStyles('', 'q::before, q::after{content:"X";content:revert}', '<p><q>A</q></p>');
    }

    public function testRevertLayerCanRevealRevert(): void
    {
        self::assertStyles('', '@layer{p{color:red}}@layer{p{color:revert}}p{color:revert-layer}');
        self::assertStyles('', '@layer{p{color:red}}@layer{p{color:var(--x,revert)}}p{color:var(--x,revert-layer)}');
        self::assertStyles('p{color:green}', '@layer{p{color:revert}}p{color:green}');
    }

    #[TestWith(['p{margin:revert 1px}'])]
    #[TestWith(['p{font:revert serif}'])]
    #[TestWith(['p{color:revert red}'])]
    #[TestWith(['p{page:revert Notes}'])]
    #[TestWith(['@page{counter-reset:revert 3}'])]
    #[TestWith(['@page{@top-center{content:revert "A"}}'])]
    public function testRevertIsOnlyValidAsAStandaloneValue(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>A</p>');
    }

    public function testFeatureQueriesRecognizeRevert(): void
    {
        self::assertStyles('p{color:green}', '@supports (display:revert) and (font:revert) and (word-wrap:revert){p{color:green}}');
    }
}
