<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class ContrastColorTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/';
    private const array SUPPORTED = [
        'contrast-color(white)' => '000000',
        'contrast-color(black)' => 'ffffff',
        'contrast-color(pink)' => '000000',
        'contrast-color(lab(0.2 0.5 0.2))' => 'ffffff',
        'contrast-color(color(srgb 10 10 10))' => '000000',
        'contrast-color(color(srgb -10 -10 -10))' => 'ffffff',
        'contrast-color(contrast-color(pink))' => 'ffffff',
        'contrast-color(currentcolor)' => 'ffffff',
        'contrast-color(buttonface)' => '000000',
        'color-mix(in srgb, contrast-color(blue) 100%, purple)' => 'ffffff',
        'contrast-color(color-mix(blue, green))' => 'ffffff',
    ];

    public function testUpstreamContrastExamples(): void
    {
        $path = self::WPT.'contrast-color/contrast-color-001';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $input = strstr($input, '<style>');
        $reference = strstr($reference, '<style>');
        self::assertIsString($input);
        self::assertIsString($reference);
        $input = str_replace(['background: var(--bgcolor);', 'color: contrast-color(var(--bgcolor));'], '', $input, $removed);
        self::assertSame(2, $removed);
        $input = preg_replace('/--bgcolor: (\w+);/', 'background: $1; color: contrast-color($1);', $input, -1, $replaced);
        self::assertIsString($input);
        self::assertSame(10, $replaced);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    #[TestWith(['valid', 17])]
    #[TestWith(['invalid', 9])]
    public function testUpstreamContrastSyntax(string $kind, int $count): void
    {
        $input = file_get_contents(self::WPT.'parsing/color-'.$kind.'-contrast-color-function.html');
        self::assertIsString($input);
        $pattern = '/test_'.$kind.'_value\("background-color", "([^"]+)"/';
        self::assertSame($count, preg_match_all($pattern, $input, $cases));
        foreach ($cases[1] as $value) {
            $color = Color::parsePaint($value);
            if ($kind === 'invalid' || (!isset(self::SUPPORTED[$value])
                && $value !== 'color-mix(contrast-color(blue) 100%, purple 0%)')) {
                self::assertNull($color, $value);
            } else {
                self::assertNotNull($color, $value);
            }
        }
    }

    public function testUpstreamComputedColors(): void
    {
        $input = file_get_contents(self::WPT.'parsing/color-computed-contrast-color-function.html');
        self::assertIsString($input);
        $pattern = '/test_computed_value\("background-color", "([^"]+)", \["([^"]+)", "([^"]+)"\]\)/';
        self::assertSame(17, preg_match_all($pattern, $input, $cases, PREG_SET_ORDER));
        $expected = self::SUPPORTED;
        $expected['contrast-color(color(srgb calc(1 + 1 / 1) calc(1 + 1 / 1) calc(1 + 1 / 1)))'] = '000000';
        foreach ($cases as [, $value, $first, $second]) {
            $color = Color::parsePaint($value);
            if (!isset($expected[$value])) {
                self::assertNull($color, $value);
                continue;
            }
            self::assertNotNull($color, $value);
            $resolved = Color::resolve($color, Color::BLACK);
            self::assertContains($resolved, [Color::parse($first), Color::parse($second)]);
            self::assertSame($expected[$value], $resolved, $value);
            unset($expected[$value]);
        }
        self::assertSame([], $expected);
    }

    public function testContrastMeetsTheMinimumForEveryGray(): void
    {
        for ($byte = 0; $byte <= 255; ++$byte) {
            $value = sprintf('contrast-color(#%02x%02x%02x)', $byte, $byte, $byte);
            $text = Color::parse($value);
            self::assertContains($text, ['000000', 'ffffff']);
            $gray = $byte / 255;
            $luminance = $gray <= 0.04045 ? $gray / 12.92 : (($gray + 0.055) / 1.055) ** 2.4;
            $ratio = $text === '000000' ? ($luminance + 0.05) / 0.05 : 1.05 / ($luminance + 0.05);
            self::assertGreaterThanOrEqual(4.5, $ratio, $value);
        }
    }

    #[TestWith(['background-color', 'maroon', 'white'])]
    #[TestWith(['outline-color', 'navy', 'white'])]
    #[TestWith(['border-color', 'yellow', 'black'])]
    #[TestWith(['text-decoration-color', 'ivory', 'black'])]
    public function testCurrentColorAfterTheCascade(string $property, string $color, string $expected): void
    {
        $html = '<p style="border:1px solid; outline:2px solid; text-decoration:underline; '
            .$property.':contrast-color(currentColor); color:'.$color.'">X</p>';
        $reference = str_replace('contrast-color(currentColor)', $expected, $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['CONTRAST-COLOR( light-dark(white,black) )', '000000'])]
    #[TestWith(['light-dark(contrast-color(rgb(0,0,128)), contrast-color(red))', 'ffffff'])]
    #[TestWith(['contrast-color(contrast-color(contrast-color(green)))', 'ffffff'])]
    #[TestWith(['contrast-color(hsl(60 100% 50%))', '000000'])]
    #[TestWith(['contrast-color(hwb(240 0% 0%))', 'ffffff'])]
    #[TestWith(['contrast-color(blue)', 'ffffff'])]
    #[TestWith(['contrast-color(red)', '000000'])]
    #[TestWith(['contrast-color(#747474)', 'ffffff'])]
    #[TestWith(['contrast-color(#757575)', '000000'])]
    public function testNestedColors(string $value, string $expected): void
    {
        self::assertSame($expected, Color::parse($value));
    }

    #[TestWith(['contrast-color(white,black)'])]
    #[TestWith(['contrast-color(blue'])]
    #[TestWith(['contrast-color(red))'])]
    #[TestWith(['contrast-color(light-dark(white,none))'])]
    #[TestWith(['contrast-color(transparent)'])]
    #[TestWith(['contrast-color(#fff0)'])]
    #[TestWith(['light-dark(white,contrast-color(red,blue))'])]
    public function testInvalidInput(string $input): void
    {
        self::assertNull(Color::parsePaint($input));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="color:'.$input.'">X</p>');
    }

    public function testPrintedLabels(): void
    {
        $path = __DIR__.'/../proof/fixtures/contrast-color-';
        $input = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testDeeplyNestedColors(): void
    {
        $value = str_repeat('contrast-color(light-dark(', 10000).'currentColor'.str_repeat(',red))', 10000);
        $color = Color::parse($value);
        self::assertNotNull($color);
        self::assertSame('000000', Color::resolve($color, '000080'));
        self::assertSame('ffffff', Color::resolve($color, 'ffff00'));
        self::assertSame('ffffff', Color::resolve(Color::parse('contrast-color('.$value.')'), '000080'));
    }

    public function testInheritedTextColor(): void
    {
        $body = '<p style="color:navy"><span style="color:contrast-color(currentColor)">Paid</span></p>';
        $reference = str_replace('contrast-color(currentColor)', 'white', $body);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($body)->output());
    }

    public function testPageAndMarginColors(): void
    {
        $input = '<style>html {color:contrast-color(currentColor); border:2px solid}'
            .'@page {background:contrast-color(currentColor); margin:36px;'
            .'@top-center {content:"Ticket"; color:contrast-color(currentColor); background:contrast-color(currentColor)}}'
            .'</style><p>Paid</p>';
        $reference = '<style>html {color:white; border:2px solid white}'
            .'@page {background:black; margin:36px; @top-center {content:"Ticket"; color:black; background:white}}'
            .'</style><p>Paid</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testFeatureQueries(): void
    {
        $css = '@supports (color:contrast-color(navy)) {p {color:green}}'
            .'@supports (color:contrast-color(transparent)) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }
}
