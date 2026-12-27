<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ColorTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/';

    public function testNamedColorsMatchTheUpstreamRgbValues(): void
    {
        $html = file_get_contents(self::WPT.'parsing/color-computed-named-color.html');
        self::assertIsString($html);
        preg_match_all('/\["([a-z]+)", "rgb\((\d+), (\d+), (\d+)\)"/', $html, $matches, PREG_SET_ORDER);
        $colors = array_column($matches, null, 1);
        self::assertCount(147, $colors);
        foreach ($colors as [, $name, $red, $green, $blue]) {
            $expected = sprintf('%02x%02x%02x', $red, $green, $blue);
            [[, $text]] = Declarations::parse('color: '.$name);
            [[, $background]] = Declarations::parse('background: '.$name);
            $border = array_column(Declarations::parse('border: 1px solid '.strtoupper($name)), 1, 0);
            self::assertSame($expected, $text, $name);
            self::assertSame($expected, $background, $name);
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                self::assertSame($expected, $border['border-'.$side.'-color'], $name);
            }
        }
    }

    public function testColorAliasesAndOpaqueHexValuesProduceTheSamePdf(): void
    {
        $expected = Pdf::html('<body style="background:#aabbcc"><p style="border:2px solid #663399; '
            .'background:#778899">Text</p></body>')->output();

        foreach (['#aBc', '#abCF', '#AaBbCcFf'] as $color) {
            $html = '<style>body { background: red; background-color: '.$color.' !important }'
                .'p { margin-top: 0; margin-bottom: 0px; background: LightSlateGrey }</style>'
                .'<body style="background: blue"><p style="border: 2px solid ReBeccAPurple">Text</p></body>';
            self::assertSame($expected, Pdf::html($html)->output());
        }

        foreach (['#639', '#639f', '#663399FF'] as $color) {
            $html = '<body style="background:#abc"><p style="border:2px solid'.$color.'; '
                .'background-color:lightslategray">Text</p></body>';
            self::assertSame($expected, Pdf::html($html)->output());
        }
    }

    public function testUpstreamColorSquaresAndInstructionsFitOnOneSheet(): void
    {
        $purple = "0.400000 0.200000 0.600000 rg\n36.00 117.00 120.00 120.00 re f";
        $red = "1.000000 0.000000 0.000000 rg\n36.00 117.00 120.00 120.00 re f";
        $green = '0.000000 0.501961 0.000000';
        $dark = '0.000000 0.466667 0.000000';
        $halves = static fn (string $rgb): array => [
            $rgb." rg\n36.00 165.00 144.00 72.00 re f",
            $rgb." rg\n36.00 93.00 144.00 72.00 re f",
        ];
        $cases = [
            'named-001' => [$red, $purple],
            'rebeccapurple-ref' => [$purple],
            'hex-001' => $halves($green),
            'hex-002' => $halves($green),
            'greensquare-ref' => [$green." rg\n36.00 93.00 144.00 144.00 re f"],
            'hex-003' => $halves($dark),
            'hex-004' => $halves($dark),
            'hex-003-ref' => [$dark." rg\n36.00 93.00 144.00 144.00 re f"],
        ];
        foreach (['rgb', 'rgba', 'hsl', 'hsla'] as $function) {
            for ($number = 1; $number <= 8; ++$number) {
                $cases[$function.'-00'.$number] = $halves($green);
            }
        }
        foreach ($cases as $file => $rectangles) {
            $sentence = in_array($purple, $rectangles, true)
                ? 'Test passes if you see a purple square and no red.'
                : 'Test passes if you see a green square, and no red.';
            $this->assertSquare($file, $rectangles, $sentence);
        }
    }

    public function testExtendedHslAndSrgbSquaresHaveTheExpectedPdfColorsAndPositions(): void
    {
        $sentence = 'Test passes if you see a single square, and not two or more rectangles of different colors.';
        foreach ([
            'hsl-009' => '0.560784 0.647059 1.000000',
            'hsl-010' => '0.533333 0.592157 0.000000',
            'hsl-011' => '0.909804 1.000000 0.894118',
        ] as $name => $rgb) {
            $this->assertSquare($name, [
                $rgb." rg\n36.00 150.00 144.00 72.00 re f",
                $rgb." rg\n36.00 114.00 144.00 36.00 re f",
                $rgb." rg\n36.00 78.00 144.00 36.00 re f",
            ], $sentence);
            $this->assertSquare($name.'-ref', [$rgb." rg\n36.00 78.00 144.00 144.00 re f"], $sentence);
        }
    }

    public function testHwbSquaresHaveTheExpectedPdfColorsAndPositions(): void
    {
        $green = ["0.000000 0.501961 0.000000 rg\n36.00 93.00 144.00 144.00 re f"];
        $black = ["0.000000 0.000000 0.000000 rg\n36.00 93.00 144.00 144.00 re f"];
        $this->assertSquare('hwb-001', $green, 'Test passes if you see a green square, and no red.');
        $this->assertSquare('hwb-002', $black, 'Test passes if you see a black square, and no red.');
        $this->assertSquare('blacksquare-ref', $black, 'Test passes if you see a black square, and no red.');

        $sentence = 'Test passes if you see a single square, and not two rectangles of different colors.';
        foreach ([
            'hwb-003' => '0.501961 0.501961 0.501961',
            'hwb-004' => '0.200000 0.701961 0.200000',
            'hwb-005' => '0.537255 0.537255 0.537255',
        ] as $name => $rgb) {
            $this->assertSquare($name, [
                $rgb." rg\n36.00 150.00 144.00 72.00 re f",
                $rgb." rg\n36.00 78.00 144.00 72.00 re f",
            ], $sentence);
            $this->assertSquare($name.'-ref', [$rgb." rg\n36.00 78.00 144.00 144.00 re f"], $sentence);
        }
    }

    private function assertSquare(string $file, array $rectangles, string $sentence): void
    {
        $sheet = new Paper(480, 384, 48);
        $html = file_get_contents(self::WPT.$file.'.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, $sheet, Font::TimesRoman);
        self::assertEquals([$sheet], $pdf->papers, $file);
        $bytes = $pdf->output();
        preg_match_all('/^[\d. ]+ rg\n[\d. ]+ re f$/m', $bytes, $drawn);
        self::assertSame($rectangles, $drawn[0], $file);
        preg_match_all('/<([a-f0-9]*)> Tj/i', $bytes, $lines);
        self::assertSame($sentence, hex2bin(implode('', $lines[1])), $file);
    }

    #[DataProvider('invalidDeclarations')]
    public function testUnsupportedValuesFailEvenInInactiveRules(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen { p { '.$declaration.' } }</style>Text');
    }

    public static function invalidDeclarations(): iterable
    {
        foreach (['#12', '#xyz', '#12345', '#123456f', '#123456fff',
            '123456', 'light blue', 'notacolor', 'current-color', 'rgb(0, 0)'] as $value) {
            yield ['color: '.$value];
            yield ['background-color: '.$value];
            yield ['border: solid 2px '.$value];
        }
        foreach (['#1231', '#123e', '#123456fe'] as $value) {
            yield ['color: '.$value];
            yield ['border: solid 2px '.$value];
        }
        yield ['color: transparent'];
        yield ['color: #1230'];
        yield ['border: solid 2px transparent red'];
        yield ['background-color: none'];
    }
}
