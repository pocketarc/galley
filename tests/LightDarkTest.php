<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Pdf;

final class LightDarkTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/';

    public function testUpstreamLightColors(): void
    {
        $html = file_get_contents(self::WPT.'css-color/light-dark-basic.html');
        self::assertIsString($html);
        self::assertSame(2, preg_match_all('/test_light_dark\("([^"]+)", "([^"]+)"/', $html, $cases, PREG_SET_ORDER));
        foreach ($cases as [, $value, $light]) {
            self::assertSame('ffffff', Color::parsePaint($light));
            self::assertSame(Color::parsePaint($light), Color::parsePaint($value), $value);
        }
    }

    public function testUpstreamGreenSquares(): void
    {
        $files = [
            'reference/ref-filled-green-100px-square-only.html',
            'css-color/light-dark-currentcolor.html',
            'css-color/light-dark-inheritance.html',
        ];
        $streams = [];
        foreach ($files as $file) {
            $html = file_get_contents(self::WPT.$file);
            self::assertIsString($html);
            self::assertSame(1, preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($html)->output(), $matches));
            $streams[] = $matches[1][0];
        }
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n36.00 666.00 75.00 75.00 re f", $streams[0]);
        self::assertSame($streams[0], $streams[1]);
        self::assertSame($streams[0], $streams[2]);
    }

    #[TestWith(['valid', 22])]
    #[TestWith(['invalid', 16])]
    public function testUpstreamSchemeValues(string $kind, int $count): void
    {
        $html = file_get_contents(self::WPT.'css-color-adjust/parsing/color-scheme-'.$kind.'.html');
        self::assertIsString($html);
        self::assertSame($count, preg_match_all('/test_'.$kind.'_value\("color-scheme", "([^"]+)"/', $html, $cases));
        foreach ($cases[1] as $scheme) {
            $css = '@supports (color-scheme: '.$scheme.') { p { color: green } }';
            $reference = $kind === 'valid' ? '<p style="color:green">X</p>' : '<p>X</p>';
            self::assertSame(Pdf::html($reference)->output(), Pdf::html('<style>'.$css.'</style><p>X</p>')->output(), $scheme);
        }
    }

    #[TestWith(['only light dark only'])]
    #[TestWith(['light ONLY only'])]
    #[TestWith(['light "dark"'])]
    #[TestWith(['only 123'])]
    #[TestWith(['light revert-rule'])]
    public function testInvalidScheme(string $scheme): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>html { color-scheme: '.$scheme.' }</style>');
    }

    #[TestWith(['valid', 22])]
    #[TestWith(['invalid', 16])]
    public function testVariableColorSchemesMatchTheUpstreamExamples(string $kind, int $count): void
    {
        $html = file_get_contents(self::WPT.'css-color-adjust/parsing/color-scheme-'.$kind.'.html');
        self::assertIsString($html);
        self::assertSame($count, preg_match_all('/test_'.$kind.'_value\("color-scheme", "([^"]+)"/', $html, $cases));
        $reference = Pdf::html('<p style="color:navy">X</p>')->output();
        foreach ($cases[1] as $scheme) {
            $css = 'p {color-scheme:var(--scheme,'.$scheme.');color:light-dark(navy,red)}';
            try {
                $pdf = Pdf::html('<style>'.$css.'</style><p>X</p>')->output();
            } catch (InvalidArgumentException $error) {
                self::assertSame('invalid', $kind, $scheme);
                self::assertStringContainsString('color-scheme', $error->getMessage());
                continue;
            }
            self::assertSame('valid', $kind, $scheme);
            self::assertSame($reference, $pdf, $scheme);
        }
    }

    public function testPrintUsesLightColors(): void
    {
        $base = __DIR__.'/../proof/fixtures/light-dark-';
        $input = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    #[TestWith(['light-dark('])]
    #[TestWith(['light-dark()'])]
    #[TestWith(['light-dark(,green)'])]
    #[TestWith(['light-dark(red,)'])]
    #[TestWith(['light-dark(red)'])]
    #[TestWith(['light-dark(red blue)'])]
    #[TestWith(['light-dark(red,green,blue)'])]
    #[TestWith(['light-dark(red,green)blue'])]
    #[TestWith(['light-dark(red,green))'])]
    #[TestWith(['light-dark(red,light-dark(blue,green)'])]
    #[TestWith(['light-dark(red,light-dark(blue,none))'])]
    #[TestWith(['light-dark(light-dark(red,blue,green),blue)'])]
    #[TestWith(['light-dark(red,rgba(0,0,0,.5%a))'])]
    #[TestWith(['light-dark(rgb(1,2,3),rgb(1,2,3'])]
    #[TestWith(['light-dark(rgb(1,2,3)blue,red)'])]
    #[TestWith(['light-dark(#fff,inherit)'])]
    #[TestWith(['light-dark(var(color),#fff)'])]
    #[TestWith(['light-dark (red,blue)'])]
    public function testInvalidPair(string $value): void
    {
        self::assertNull(Color::parsePaint($value));
        $this->expectException(InvalidArgumentException::class);
        Declarations::parse('background-color:'.$value);
    }

    #[TestWith(['light-dark(red,rgba(0,0,0,.5))', '#ff0000'])]
    #[TestWith(['light-dark(#fff8, red)', '#ffffff88'])]
    #[TestWith(['light-dark(light-dark(rgb(0 0 0 / .4), blue), #f008)', '#00000066'])]
    #[TestWith(['light-dark(color-mix(in srgb, red, transparent), #fff8)', '#ff000080'])]
    public function testLightDarkAcceptsPartialOpacityInEitherArgument(string $value, string $expected): void
    {
        $html = '<p style="background:'.$value.'">X</p>';
        self::assertSame(Pdf::html(str_replace($value, $expected, $html))->output(), Pdf::html($html)->output());
    }

    public function testDeeplyNestedPairs(): void
    {
        $left = str_repeat('light-dark(', 10000).'green'.str_repeat(',red)', 10000);
        $right = str_repeat('light-dark(blue,', 10000).'red'.str_repeat(')', 10000);
        self::assertSame('008000', Color::parse($left));
        self::assertSame('0000ff', Color::parse($right));
        self::assertNull(Color::parse(str_replace('red', 'none', $right)));
    }

    public function testTransparentPaintAndText(): void
    {
        $value = 'light-dark(transparent, red)';
        self::assertSame(Color::TRANSPARENT, Color::parsePaint($value));
        self::assertNull(Color::parse($value));
        self::assertSame('008000', Color::parse("LIGHT-DARK(\r\nGreen \t,\f#0000 )"));
        self::assertSame(Pdf::html('<p>X</p>')->output(), Pdf::html('<p style="background:'.$value.'">X</p>')->output());
    }

    #[TestWith(['background', 'none %s padding-box'])]
    #[TestWith(['outline', '1px solid %s'])]
    #[TestWith(['border-color', 'blue %s red'])]
    #[TestWith(['border-block', '%s solid 2px'])]
    #[TestWith(['text-decoration', 'underline %s solid'])]
    public function testColorShorthands(string $name, string $format): void
    {
        $format = '<p style="'.$name.':'.$format.'">X</p>';
        $color = 'Light-Dark(/**/rgb(0,128,0) , light-dark(hwb(0 0% 0%), color(srgb 0 0 1)))';
        self::assertSame(Pdf::html(sprintf($format, 'green'))->output(), Pdf::html(sprintf($format, $color))->output());
    }

    public function testFeatureQueriesCheckBothColors(): void
    {
        $css = '@supports (color: light-dark(navy, white)) { p {color: navy} }'
            .'@supports (color: light-dark(red, light-dark(blue, bogus))) { p {display:none} }';
        self::assertSame(Pdf::html('<p style="color:navy">X</p>')->output(), Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    #[TestWith(['dark'])]
    #[TestWith(['ONLY dark'])]
    #[TestWith(['custom dark only'])]
    #[TestWith(['only 暗'])]
    #[TestWith(['lumière light dark'])]
    #[TestWith(['DARK/**/Light'])]
    public function testSchemeFallback(string $scheme): void
    {
        $html = '<style>html, body, p, span {color-scheme:'.$scheme.'}'
            .'@media (prefers-color-scheme:light) {span{color:light-dark(navy,white)}}</style><p><span>X</span></p>';
        self::assertSame(Pdf::html('<p style="color:navy">X</p>')->output(), Pdf::html($html)->output());
    }

    public function testCurrentColorInheritsTheTextColor(): void
    {
        $html = '<p style="color:green"><span style="color:light-dark(currentColor, red)">X</span></p>';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html($html)->output());
    }
}
