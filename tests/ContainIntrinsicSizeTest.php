<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class ContainIntrinsicSizeTest extends PaginationTestCase
{
    public function testHiddenBlocksMatchTheFixedHeightReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/contain-intrinsic-size-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/contain-intrinsic-size-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame([[['Orders', 10, 24], ['Fees', 10, 82], ['Total', 10, 102]]],
            $this->lines($this->pages($html, '', '')));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['none', 0])]
    #[TestWith(['1px', 1])]
    #[TestWith(['2em 3px', 3])]
    #[TestWith(['5px 5px', 5])]
    #[TestWith(['none none', 0])]
    #[TestWith(['1px none', 0])]
    #[TestWith(['none 1px', 1])]
    #[TestWith(['auto 1px 1px', 1])]
    #[TestWith(['1px auto 1px', 1])]
    #[TestWith(['auto 1px auto 1px', 1])]
    public function testValidShorthandsSetTheHeight(string $value, int $height): void
    {
        $this->assertHeight('contain-intrinsic-size:'.$value, $height);
    }

    #[TestWith(['legacy'])]
    #[TestWith(['auto legacy'])]
    #[TestWith(['auto legacy auto'])]
    #[TestWith(['10%'])]
    #[TestWith(['2em 3px 5px'])]
    #[TestWith(['1px 1%'])]
    #[TestWith(['1px auto auto'])]
    #[TestWith(['-1px'])]
    #[TestWith(['auto'])]
    #[TestWith(['auto 1px 1px auto'])]
    #[TestWith(['1px 1px auto'])]
    public function testInvalidShorthandsAreRejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<div hidden=until-found style="contain-intrinsic-size:'.$value.'">Hidden</div>');
    }

    #[TestWith(['none', 0])]
    #[TestWith(['1px', 1])]
    #[TestWith(['2em', 32])]
    #[TestWith(['auto 1px', 1])]
    #[TestWith(['auto none', 0])]
    public function testValidLonghandsRespectTheAxis(string $value, int $height): void
    {
        foreach (['height', 'block-size', 'width', 'inline-size'] as $axis) {
            $this->assertHeight('contain-intrinsic-'.$axis.':'.$value, in_array($axis, ['height', 'block-size'], true) ? $height : 0);
        }
    }

    #[TestWith(['legacy'])]
    #[TestWith(['-1px'])]
    #[TestWith(['1px 1px'])]
    #[TestWith(['1px none'])]
    #[TestWith(['auto 1px auto'])]
    #[TestWith(['20%'])]
    #[TestWith(['1px auto'])]
    #[TestWith(['none auto'])]
    public function testInvalidLonghandsAreRejected(string $value): void
    {
        foreach (['height', 'block-size', 'width', 'inline-size'] as $axis) {
            $css = 'contain-intrinsic-'.$axis.':'.$value;
            try {
                Pdf::html('<div style="'.$css.'">Hidden</div>');
                self::fail($css);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
    }

    #[TestWith(['contain-intrinsic-size:12px;height:0', 0])]
    #[TestWith(['height:10px;contain-intrinsic-size:20px', 10])]
    #[TestWith(['min-height:16px;contain-intrinsic-height:12px', 16])]
    #[TestWith(['max-height:8px;contain-intrinsic-block-size:20px', 8])]
    #[TestWith(['min-height:14px;max-height:8px;contain-intrinsic-block-size:20px', 14])]
    #[TestWith(['padding:4px;box-sizing:border-box;contain-intrinsic-size:12px', 20])]
    #[TestWith(['padding:4px;box-sizing:border-box;max-height:16px;contain-intrinsic-size:24px', 16])]
    #[TestWith(['padding:4px;box-sizing:border-box;min-height:18px;contain-intrinsic-size:8px', 18])]
    #[TestWith(['padding:4px;box-sizing:border-box;max-height:0;contain-intrinsic-size:18px', 8])]
    #[TestWith(['padding:4px;max-height:16px;contain-intrinsic-size:24px', 24])]
    #[TestWith(['contain-intrinsic-size:calc(1px - 4px)', 0])]
    #[TestWith(['contain-intrinsic-size:auto none auto max(1em, 10px)', 16])]
    #[TestWith(['contain-intrinsic-size:0 calc(1em + 2px);font-size:18px', 20])]
    #[TestWith(['contain-intrinsic-size:24px;contain-intrinsic-height:unset', 0])]
    #[TestWith(['contain-intrinsic-size:24px;contain-intrinsic-height:initial', 0])]
    #[TestWith(['contain-intrinsic-size:24px;contain-intrinsic-block-size:revert', 0])]
    #[TestWith(['contain-intrinsic-height:12px!important;contain-intrinsic-size:8px', 12])]
    #[TestWith(['--size:1px 14px;contain-intrinsic-size:var(--size);contain-intrinsic-inline-size:none', 14])]
    #[TestWith(['contain-intrinsic-height:14px;contain-intrinsic-size:var(--missing)', 0])]
    #[TestWith(['contain-intrinsic-size:12px;display:none', 0])]
    #[TestWith(['contain-intrinsic-size:12px;content-visibility:visible', 20])]
    public function testHiddenContentUsesTheFallbackHeight(string $rules, int $height): void
    {
        $this->assertHeight($rules, $height);
    }

    private function assertHeight(string $rules, int $height): void
    {
        $body = '<div hidden=until-found style="'.$rules.'">Hidden</div><p>Total</p>';
        $lines = $this->lines($this->pages($body, '', ''))[0];
        self::assertSame(['Total', 48, 62 + $height], end($lines), $rules);
    }

    public function testVisibleContentKeepsItsNaturalHeight(): void
    {
        $body = '<div>Orders</div><div hidden=until-found style="content-visibility:visible">Fees</div>';
        self::assertSame(Pdf::html($body)->output(), Pdf::html('<style>div{contain-intrinsic-size:60px}</style>'.$body)->output());
    }

    public function testOnlyClosedDisclosuresUseTheFallback(): void
    {
        $body = '<details><summary>Orders</summary>Hidden</details><p>Total</p>';
        $css = '@supports (contain-intrinsic-size:auto none 10px){details::details-content{contain-intrinsic-height:10px}}';
        self::assertSame([[['Orders', 64, 62], ['Total', 48, 92]]], $this->lines($this->pages($body, $css, '')));
        $body = str_replace(['<details>', 'Hidden'], ['<details open>', 'Fees'], $body);
        self::assertSame([[['Orders', 64, 62], ['Fees', 48, 82], ['Total', 48, 102]]], $this->lines($this->pages($body, $css, '')));
    }

    public function testInheritedLengthsUseTheParentFont(): void
    {
        $body = '<section><div><p hidden=until-found>Hidden</p></div></section><p>Total</p>';
        $css = 'section{font-size:12px;contain-intrinsic-size:1px 2em}div{font-size:16px;contain-intrinsic-size:inherit}'
            .'div p{font-size:20px;contain-intrinsic-block-size:inherit}';
        self::assertSame([[['Total', 48, 86]]], $this->lines($this->pages($body, $css, '')));
        self::assertSame([[['Total', 48, 62]]], $this->lines($this->pages($body, $css.'div{contain-intrinsic-height:unset}', '')));
    }

    #[TestWith(['', 180])]
    #[TestWith(['max-height:0', 120])]
    #[TestWith(['height:0', 120])]
    #[TestWith(['height:50%', 180])]
    #[TestWith(['contain-intrinsic-height:none', 120])]
    #[TestWith(['contain-intrinsic-height:calc(1px - 2px)', 120])]
    public function testTheFirstNonemptyBlockSelectsTheSheet(string $extra, int $width): void
    {
        $css = '@page{size:120px 80px;margin:0}@page Cover{size:180px 80px}'
            .'section{page:Cover;contain-intrinsic-height:12px;'.$extra.'}';
        $pdf = Pdf::html('<style>'.$css.'</style><section hidden=until-found>Hidden</section><p>Total</p>');
        self::assertSame($width, $pdf->paper->widthPx);
    }

    public function testHiddenContentCanMoveTheNextLineToAnotherSheet(): void
    {
        $body = '<p>Orders</p><section hidden=until-found>Hidden</section><p>Total</p>';
        $css = '@page{size:120px 48px;margin:0}section{contain-intrinsic-size:none 10px}';
        $this->assertPdfPages($css, $body, ['Orders', 'Total']);
        $this->assertPdfPages($css.'section{max-height:8px}', $body, ['OrdersTotal']);
    }

    public function testTheFallbackUsesThePrintingViewport(): void
    {
        $body = '<section hidden=until-found>Hidden</section><p>Total</p>';
        $css = '@page{size:180px 120px;margin:0}section{contain-intrinsic-size:10vh}';
        self::assertSame([[['Total', 0, 26]]], $this->lines($this->pages($body, $css, '')));
    }

    public function testPercentageHeightsNeedADefiniteParent(): void
    {
        $body = '<section><div hidden=until-found>Hidden</div><p>Total</p></section>';
        $css = 'div{height:50%;contain-intrinsic-height:10px}';
        self::assertSame([[['Total', 48, 72]]], $this->lines($this->pages($body, $css, '')));
        self::assertSame([[['Total', 48, 92]]], $this->lines($this->pages($body, $css.'section{height:60px}', '')));
    }

    public function testWidthDoesNotConstrainTheBlock(): void
    {
        $body = '<section hidden=until-found style="height:16px;border:2px solid">Hidden</section>';
        $css = 'section{contain-intrinsic-size:10px 80px}';
        self::assertSame(Pdf::html($body)->output(), Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    #[TestWith(['@page{contain-intrinsic-height:12px}'])]
    #[TestWith(['span{contain-intrinsic-size:12px}'])]
    #[TestWith(['p::after{contain-intrinsic-size:12px}'])]
    #[TestWith(['p{contain-intrinsic-height:calc(0% + 1px)}'])]
    #[TestWith(['p{contain-intrinsic-size:auto -1px}'])]
    #[TestWith(['p{contain-intrinsic-size:1px initial}'])]
    #[TestWith(['p{contain-intrinsic-size:1px unset}'])]
    #[TestWith(['p{contain-intrinsic-size:auto inherit}'])]
    #[TestWith(['p{contain-intrinsic-size:calc(1 + 2)}'])]
    public function testUnsupportedRulesAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>Fees</span></p>');
    }
}
