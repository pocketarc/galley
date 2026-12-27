<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Pdf;

final class PrintColorAdjustmentTest extends TestCase
{
    public function testUpstreamPrintValues(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/wpt/css/css-color-adjust/parsing/print-color-adjust.html');
        self::assertIsString($input);
        $pattern = "/test_valid_value\('([^']+)', '([^']+)', '([^']+)'\)/";
        self::assertSame(4, preg_match_all($pattern, $input, $cases, PREG_SET_ORDER));
        foreach ($cases as [, $name, $value, $expected]) {
            self::assertSame([['print-color-adjust', $expected, false]], Declarations::parse($name.':'.$value));
        }
    }

    #[TestWith(['print-color-adjust'])]
    #[TestWith(['color-adjust'])]
    #[TestWith(['-webkit-print-color-adjust'])]
    public function testPrintHintsUseTheSameProperty(string $name): void
    {
        foreach (['EXACT' => 'exact', 'economy' => 'economy', 'initial' => 'economy', 'unset' => null, 'inherit' => null] as $value => $expected) {
            self::assertSame([['print-color-adjust', $expected, true]], Declarations::parse($name.':'.$value.' !important'));
        }
    }

    public function testPrintHintsKeepTheSpecifiedColors(): void
    {
        $rule = 'p {color:white; background:navy} span{color:black; background:yellow}';
        $body = '<p>Order 17 <span>Paid</span></p>';
        $reference = Pdf::html('<style>'.$rule.'</style>'.$body)->output();
        foreach (['exact', 'economy', 'initial', 'unset', 'inherit'] as $value) {
            $hint = 'html, body, p, span, p::before {print-color-adjust:'.$value.'}';
            self::assertSame($reference, Pdf::html('<style>'.$hint.$rule.'</style>'.$body)->output());
        }
    }

    public function testForcedColorHintsLeaveThePaletteAlone(): void
    {
        $body = '<p style="color:green"><span>Paid</span></p>';
        foreach (['auto', 'none', 'preserve-parent-color', 'unset', 'inherit', 'initial'] as $value) {
            $css = '* {forced-color-adjust:'.$value.'} @media (forced-colors:active) {p{display:none}}';
            self::assertSame(Pdf::html($body)->output(), Pdf::html('<style>'.$css.'</style>'.$body)->output());
        }
    }

    public function testFeatureQueriesRejectInvalidHints(): void
    {
        $css = '@supports (print-color-adjust: none) or (forced-color-adjust: exact) {p {display:none}}'
            .'@supports (-webkit-print-color-adjust: exact) and (forced-color-adjust: auto) {p {color:green}}';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    #[TestWith(['print-color-adjust:auto'])]
    #[TestWith(['print-color-adjust:exact economy'])]
    #[TestWith(['-webkit-print-color-adjust:none'])]
    #[TestWith(['color-adjust:preserve-parent-color'])]
    #[TestWith(['forced-color-adjust:exact'])]
    #[TestWith(['forced-color-adjust:auto none'])]
    #[TestWith(['forced-color-adjust:inherit none'])]
    public function testInvalidAdjustment(string $hint): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p {'.$hint.'}}</style><p>X</p>');
    }

    public function testPrintedLabel(): void
    {
        $base = __DIR__.'/../proof/fixtures/print-adjustment-';
        $input = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }
}
