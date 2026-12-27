<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageVariablesTest extends TestCase
{
    private function compare(string $css, string $reference): void
    {
        $pdf = static fn (string $style) => Pdf::html('<style>'.$style.'</style><p>X</p>')->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    public function testPagesInheritRootVariablesAndMarginBoxesInheritPageVariables(): void
    {
        $this->compare(':root{--ink:navy;--fixed:var(--ink)}@page{--ink:green;background:var(--fixed);'
            .'@top-left{content:"A";color:var(--ink)}}p{color:var(--ink)}',
            '@page{background:navy;@top-left{content:"A";color:green}}p{color:navy}');
        $input = '<html style="--face:\'Times Roman\'"><style>@page{font:16px var(--face);'
            .'@top-left{content:"A"}}</style><p>X</p></html>';
        $ref = '<style>@page{font:16px Times;@top-left{content:"A"}}</style><p>X</p>';
        self::assertSame(Pdf::html($ref)->output(), Pdf::html($input)->output());
    }

    public function testMarginBoxesResolveTheirOwnVariablesAfterTheCascade(): void
    {
        $this->compare('@page{--a:navy;@top-left{--a:var(--b);--b:var(--a);content:"X";color:var(--a,maroon)}'
            .'@top-center{content:"Y";color:var(--a)}@top-right{content:"Z";color:var(--a);--a:green!important}}'
            .'@page:first{@top-right{--a:purple}}',
            '@page{@top-left{content:"X";color:maroon}@top-center{content:"Y";color:navy}@top-right{content:"Z";color:green}}');
        $this->compare('@page{--a:green;@top-left{--a:initial;content:"A";color:var(--a,red)}}',
            '@page{@top-left{content:"A";color:red}}');
    }

    public function testPageAndMarginBoxShorthandsKeepWinningLonghands(): void
    {
        $this->compare('@page{--b:3px solid green;--f:bold 18px/24px "Times Roman";border:var(--b);'
            .'border-left-width:6px;@top-left{content:"A";font:var(--f);font-size:16px;'
            .'--u:underline red;text-decoration:var(--u)}}',
            '@page{border:3px solid green;border-left-width:6px;'
            .'@top-left{content:"A";font:bold 16px/24px Times;text-decoration:underline red}}');
        $this->compare('@page{--n:rotate-left;page-orientation:var(--n);--c:navy;outline:1px solid var(--c)}',
            '@page{page-orientation:rotate-left;outline:1px solid navy}');
    }

    public function testVariablesCanChangePageSizeByNameAndPosition(): void
    {
        $flow = Flow::read('<style>@page{--w:200px;size:var(--w) 100px;margin:10px}'
            .'@page:first{--w:230px}@page:left{--w:180px}@page Orders{--w:240px}@page Orders:left{--w:260px}'
            .'p+p{break-before:page}</style><p>X</p><p>Y</p>', new Paper());
        self::assertTrue($flow->needsSectionPlan());
        foreach (['' => [230, 180, 200], 'Orders' => [240, 260, 240]] as $name => $widths) {
            foreach ($widths as $index => $width) {
                self::assertSame($width, $flow->paperFor($name, $index)->widthPx);
            }
            self::assertSame($flow->paperFor($name, 1), $flow->paperFor($name, 3));
        }
        $this->compare('@page{--w:100px;--p:2px;inline-size:var(--w);min-block-size:var(--w);margin:var(--p);padding:var(--p)}',
            '@page{width:100px;min-height:100px;margin:2px;padding:2px}');
    }

    public function testVariablePageFontsAffectRelativeSizes(): void
    {
        $flow = Flow::read('<style>@page{--f:16px;size:10em 100px;margin:10px;font-size:var(--f)}'
            .'@page:left{--f:12px}p+p{break-before:page}</style><p>X</p><p>Y</p>', new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertSame(160, $flow->paper->widthPx);
        self::assertSame(120, $flow->paperFor('', 1)->widthPx);
    }

    public function testVariableBordersChangeThePrintableArea(): void
    {
        $flow = Flow::read('<style>@page{--b:none;size:200px 100px;margin:10px;border:var(--b)}'
            .'@page:left{--b:3px solid green}p+p{break-before:page}</style><p>X</p><p>Y</p>', new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertSame(180, $flow->paper->printableWidthPx);
        self::assertSame(174, $flow->paperFor('', 1)->printableWidthPx);
    }

    public function testVariablesUseTheMarginBoxLengthRules(): void
    {
        $this->compare('@page{--s:10px;--w:84px;@top-left{content:"A";--m:-2px;--b:border-box;'
            .'margin-inline:var(--m);box-sizing:var(--b);inline-size:var(--w);padding-inline:var(--s);background:green}}',
            '@page{@top-left{content:"A";margin-inline:-2px;box-sizing:border-box;width:84px;padding-inline:10px;background:green}}');
    }

    public function testMissingVariablesResetPageAndMarginBoxProperties(): void
    {
        $this->compare('@page{margin:32px;size:100px;size:var(--s);padding:8px;padding:var(--gap);'
            .'@top-left{content:"A";width:60px;width:var(--w);background:var(--x);color:var(--ink)}}',
            '@page{margin:32px;@top-left{content:"A"}}');
        $this->compare('@page{margin:var(--m);width:initial;max-height:unset;box-sizing:unset}', '@page{margin:0}');
    }

    public function testPageAndMarginColorsUseTheLocalFontSize(): void
    {
        $this->compare('@page{--ink:rgb(calc(50% + 10% * sign(1em - 10px)) 0 0);font-size:10px;background:var(--ink);'
            .'@top-left{content:"A";font-size:20px;color:var(--ink)}}',
            '@page{font-size:10px;background:#800000;@top-left{content:"A";font-size:20px;color:#990000}}');
    }

    public function testSizeDependentMediaRulesCannotOverridePageSizeWithAVariable(): void
    {
        $this->compare('@page{size:300px}@media (width:8.5in){@page{--gap:12px;size:var(--gap)!important;margin:var(--gap)}}',
            '@page{size:300px;margin:12px}');
    }

    #[TestWith(['size:var(--a);--a:0'])]
    #[TestWith(['--a:10vw;margin:var(--a)'])]
    #[TestWith(['--x:-1px;margin:var(--x)'])]
    #[TestWith(['@top-left{--a:2vw;content:"X";width:var(--a)}'])]
    #[TestWith(['@top-left{--a:blue;content:"X";width:var(--a)}'])]
    #[TestWith(['--:x'])]
    #[TestWith(['--a:5px;text-decoration:var(--a)'])]
    public function testInvalidPageValuesFailAfterSubstitution(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page{'.$rule.'}</style>X');
    }

    public function testPageVariablesMatchTheReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/page-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertSame([240, 200, 220], array_column($pdf->papers, 'widthPx'));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        $flow = Flow::read($html, new Paper());
        foreach (['800080', '008000', '000080'] as $index => $ink) {
            self::assertSame([$ink, '800000'], array_column($flow->marginsFor('', $index)['boxes'], 'color'));
        }
    }
}
