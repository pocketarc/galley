<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class SystemColorTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/';

    public function testUpstreamSystemColors(): void
    {
        $expected = [
            'Canvas' => 'ffffff', 'CanvasText' => '000000',
            'LinkText' => '0000ff', 'VisitedText' => '551a8b', 'ActiveText' => 'cc0000',
            'ButtonFace' => 'efefef', 'ButtonText' => '000000', 'ButtonBorder' => '595959',
            'Field' => 'ffffff', 'FieldText' => '000000', 'GrayText' => '555555',
            'Highlight' => 'b3d7ff', 'HighlightText' => '000000',
            'SelectedItem' => 'b3d7ff', 'SelectedItemText' => '000000',
            'AccentColor' => 'b3d7ff', 'AccentColorText' => '000000',
            'Mark' => 'ffff00', 'MarkText' => '000000',
        ];
        $html = file_get_contents(self::WPT.'parsing/color-valid-system-color.html');
        self::assertIsString($html);
        $pattern = '/test_valid_value\("color", "(\w+)", "(\w+)"\)/';
        self::assertSame(19, preg_match_all($pattern, $html, $cases, PREG_SET_ORDER));
        foreach ($cases as [, $name, $lowercase]) {
            self::assertArrayHasKey($name, $expected);
            self::assertSame($expected[$name], Color::parse($name), $name);
            self::assertSame($expected[$name], Color::parsePaint($lowercase), $lowercase);
            self::assertSame($expected[$name], Color::parse(strtoupper($name)), $name);
            unset($expected[$name]);
        }
        self::assertSame([], $expected);
    }

    public function testUpstreamAliases(): void
    {
        for ($i = 1; $i <= 23; ++$i) {
            $input = file_get_contents(self::WPT.sprintf('deprecated-sameas-%03d.html', $i));
            self::assertIsString($input);
            self::assertSame(1, preg_match('/@supports \(color: (\w+)\)/', $input, $name));
            self::assertSame(1, preg_match('/href="deprecated-sameas-(\w+)-ref.html"/', $input, $reference));
            $expected = Color::parse($reference[1]);
            self::assertNotNull($expected);
            self::assertSame($expected, Color::parse($name[1]), $name[1]);
            self::assertSame($expected, Color::parsePaint(strtoupper($name[1])), $name[1]);
        }
    }

    public function testPrintedPalette(): void
    {
        $base = __DIR__.'/../proof/fixtures/system-colors-';
        $input = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testLinksAndMarkedTextUseThePrintPalette(): void
    {
        $html = '<p id="order"><mark>Paid</mark> <a href="#order">Details</a></p>';
        $css = 'a{color:LinkText} mark{background:Mark; color:MarkText}';
        self::assertSame(Pdf::html($html)->output(), Pdf::html('<style>'.$css.'</style>'.$html)->output());
    }

    public function testSystemColorsDoNotDependOnTheHostTheme(): void
    {
        $html = '<p style="color-scheme:dark; color:light-dark(WindowText,Canvas); background:Highlight">X</p>';
        self::assertSame(Pdf::html('<p style="color:black; background:#b3d7ff">X</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['Canvas', ['CanvasText', 'LinkText', 'VisitedText', 'ActiveText', 'ButtonBorder']])]
    #[TestWith(['Field', ['FieldText', 'ButtonBorder']])]
    #[TestWith(['ButtonFace', ['ButtonText', 'ButtonBorder']])]
    #[TestWith(['Mark', ['MarkText']])]
    #[TestWith(['AccentColor', ['AccentColorText']])]
    #[TestWith(['Highlight', ['HighlightText']])]
    #[TestWith(['SelectedItem', ['SelectedItemText']])]
    public function testSystemColorContrast(string $background, array $foregrounds): void
    {
        $light = $this->luminance($background);
        foreach ([...$foregrounds, 'GrayText'] as $foreground) {
            $dark = $this->luminance($foreground);
            self::assertGreaterThanOrEqual(4.5, ($light + 0.05) / ($dark + 0.05), $background.' / '.$foreground);
        }
    }

    private function luminance(string $name): float
    {
        $hex = Color::parse($name);
        self::assertIsString($hex);
        [$red, $green, $blue] = array_map(static function (string $byte): float {
            $channel = hexdec($byte) / 255;

            return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }

    #[TestWith(['GreyText'])]
    #[TestWith(['Canvas-Text'])]
    #[TestWith(['ButtonBackground'])]
    public function testUnknownColor(string $value): void
    {
        self::assertNull(Color::parse($value));
        self::assertNull(Color::parsePaint('light-dark(white,'.$value.')'));
    }
}
