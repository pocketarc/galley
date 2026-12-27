<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Paper;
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
            $doc = Markup::parse('<p style="--ink:'.$value.';'.$name.':var(--ink)">X</p>');
            $p = $doc->querySelector('p');
            self::assertNotNull($p);
            $paper = new Paper();
            $style = (new Stylesheet($doc, $paper))->properties($p, $paper);
            self::assertSame($expected, $style['print-color-adjust']);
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

    #[TestWith(['print-color-adjust'])]
    #[TestWith(['color-adjust'])]
    #[TestWith(['-webkit-print-color-adjust'])]
    public function testVariablePrintHintsShareOneCascadeEntry(string $name): void
    {
        $css = '--ink:exact;'.$name.':var(--ink)!important;print-color-adjust:economy;'
            .'forced-color-adjust:var(--fallback,preserve-parent-color)';
        $doc = Markup::parse('<p style="'.$css.'">X</p>');
        $p = $doc->querySelector('p');
        self::assertNotNull($p);
        $paper = new Paper();
        $style = (new Stylesheet($doc, $paper))->properties($p, $paper);
        self::assertSame('exact', $style['print-color-adjust']);
        self::assertSame('preserve-parent-color', $style['forced-color-adjust']);
        self::assertArrayNotHasKey('color-adjust', $style);
        self::assertArrayNotHasKey('-webkit-print-color-adjust', $style);
    }

    public function testPrintHintVariablesKeepLightColorsAndLeftPadding(): void
    {
        $base = __DIR__.'/../proof/fixtures/print-hint-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testMissingVariablesRestoreColorAndWritingDefaults(): void
    {
        $css = 'p {--cycle:var(--cycle);print-color-adjust:var(--missing);forced-color-adjust:var(--cycle);'
            .'color-scheme:var(--missing);direction:var(--cycle);writing-mode:var(--missing)}';
        $doc = Markup::parse('<style>'.$css.'</style><p>X</p>');
        $p = $doc->querySelector('p');
        self::assertNotNull($p);
        $paper = new Paper();
        $style = (new Stylesheet($doc, $paper))->properties($p, $paper);
        self::assertSame('light', $style['color-scheme']);
        self::assertSame('horizontal-tb', $style['writing-mode']);
        self::assertSame('ltr', $style['direction']);
        self::assertNull($style['print-color-adjust']);
        self::assertNull($style['forced-color-adjust']);
    }

    #[TestWith(['p {--value:rtl;direction:var(--value,ltr)}', 'direction:rtl'])]
    #[TestWith(['p {writing-mode:var(--mode,vertical-rl)}', 'writing-mode:vertical-rl'])]
    #[TestWith(['p {color-adjust:var(--ink,none)}', 'color-adjust:none'])]
    #[TestWith(['p {forced-color-adjust:var(--ink,exact)}', 'forced-color-adjust:exact'])]
    #[TestWith(['p::before {content:"A";print-color-adjust:var(--x,none)}', 'print-color-adjust:none'])]
    #[TestWith(['p {position:var(--position,fixed)}', 'position:var(--position,fixed)'])]
    #[TestWith(['p {content:var(--value,none)}', 'content:var(--value,none)'])]
    #[TestWith(['@page {color-scheme:var(--scheme,light)}', 'color-scheme:var(--scheme,light)'])]
    #[TestWith(['@page {@top-left {direction:var(--dir,ltr)}}', 'margin box'])]
    public function testUnsupportedPropertiesAndValuesStillFailWithVariables(string $css, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>'.$css.'</style><p>X</p>');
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
