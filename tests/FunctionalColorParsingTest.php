<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;

final class FunctionalColorParsingTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/parsing/';

    public function testUpstreamHslValues(): void
    {
        $valid = file_get_contents(self::WPT.'color-valid-hsl.html');
        self::assertIsString($valid);
        preg_match_all('/^\s*\["([^"]+)", "([^"]+)"\]/m', $valid, $cases, PREG_SET_ORDER);
        self::assertCount(60, $cases);
        $accepted = 0;
        foreach ($cases as [, $input, $expected]) {
            if (str_contains($input, 'calc(') || str_contains($input, ' / ')) {
                self::assertNull(Color::parse($input), $input);
                continue;
            }
            if (preg_match('/^rgb\((\d+), (\d+), (\d+)\)$/', $expected, $rgb)) {
                $hex = sprintf('%02x%02x%02x', $rgb[1], $rgb[2], $rgb[3]);
            } else {
                $hex = match ($expected) {
                    'hsl(none none none)', 'hsl(120 none none)', 'hsl(120 80% none)', 'hsl(120 30% none)' => '000000',
                    'hsl(120 none 50%)' => '808080',
                    'hsl(none 100% 50%)' => 'ff0000',
                    default => self::fail($expected),
                };
            }
            self::assertSame($hex, Color::parse($input), $input);
            ++$accepted;
        }
        self::assertSame(22, $accepted);

        $invalid = file_get_contents(self::WPT.'color-invalid-hsl.html');
        self::assertIsString($invalid);
        preg_match_all('/^\s*\["([^"]+)"/m', $invalid, $cases);
        self::assertCount(23, $cases[1]);
        foreach ($cases[1] as $input) {
            self::assertNull(Color::parse($input), $input);
        }
    }

    public function testUpstreamColorFunctionValuesInSrgb(): void
    {
        $html = file_get_contents(self::WPT.'color-valid-color-function.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_value\("color", `color\(\$\{colorSpace\} ([^`]+)\)`/',
            $html, $cases);
        self::assertCount(34, $cases[1]);
        $accepted = 0;
        foreach ($cases[1] as $arguments) {
            $input = 'color(srgb '.$arguments.')';
            $hex = match ($arguments) {
                '0% 0% 0%', '0 0 0 / 1', '0 0 0 / 110%', '0 0 0 / 300%', 'none none none',
                '50% -160 160', '50% -200 200', '-200 -200 -200' => '000000',
                '10% 10% 10%' => '1a1a1a',
                '.2 .2 25%' => '333340',
                '200 200 200', '200 200 200 / 200', '200% 200% 200%', '200% 200% 200% / 200%' => 'ffffff',
                default => null,
            };
            self::assertSame($hex, Color::parse($input), $input);
            if ($hex !== null) {
                ++$accepted;
            }
        }
        self::assertSame(14, $accepted);
    }

    public function testInvalidUpstreamColorFunctionSyntax(): void
    {
        $html = file_get_contents(self::WPT.'color-invalid-color-function.html');
        self::assertIsString($html);
        $rgb = explode('for (const colorSpace of XYZ_SPACES)', $html)[0];
        preg_match_all('/test_invalid_value\("color", `([^`]+)`/', $rgb, $templates);
        preg_match_all('/test_invalid_value\("color", "([^"]+)"/', $html, $literals);
        self::assertCount(13, $templates[1]);
        self::assertCount(13, $literals[1]);
        foreach (array_merge($templates[1], $literals[1]) as $case) {
            $input = str_replace('${colorSpace}', 'srgb', $case);
            self::assertNull(Color::parse($input), $input);
        }
    }
}
