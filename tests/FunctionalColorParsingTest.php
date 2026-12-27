<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;

final class FunctionalColorParsingTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/parsing/';

    #[TestWith(['hsl', 60, 26, 23])]
    #[TestWith(['hwb', 39, 19, 6])]
    public function testUpstreamHueFunctions(string $name, int $validCount, int $supportedCount, int $invalidCount): void
    {
        $valid = file_get_contents(self::WPT.'color-valid-'.$name.'.html');
        self::assertIsString($valid);
        preg_match_all('/^\s*\["([^"]+)", "([^"]+)"\]/m', $valid, $cases, PREG_SET_ORDER);
        self::assertCount($validCount, $cases);
        $accepted = 0;
        foreach ($cases as [, $input, $expected]) {
            if (!str_starts_with($expected, 'rgb(') && (str_contains($input, 'calc(') || str_contains($input, ' / '))) {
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
                    'hwb(none none none)' => 'ff0000',
                    'hwb(120 none none)' => '00ff00',
                    'hwb(120 80% none)' => 'ccffcc',
                    'hwb(120 none 50%)' => '008000',
                    'hwb(120 30% none)' => '4dff4d',
                    default => self::fail($expected),
                };
            }
            self::assertSame($hex, Color::parse($input), $input);
            ++$accepted;
        }
        self::assertSame($supportedCount, $accepted);

        $invalid = file_get_contents(self::WPT.'color-invalid-'.$name.'.html');
        self::assertIsString($invalid);
        preg_match_all('/^\s*\["([^"]+)"/m', $invalid, $cases);
        self::assertCount($invalidCount, $cases[1]);
        foreach ($cases[1] as $input) {
            self::assertNull(Color::parse($input), $input);
        }
    }

    #[TestWith(['srgb', '1a1a1a', '333340'])]
    #[TestWith(['srgb-linear', '595959', '7c7c89'])]
    #[TestWith(['display-p3', '1a1a1a', '333341'])]
    #[TestWith(['display-p3-linear', '595959', '7c7c8a'])]
    #[TestWith(['a98-rgb', '131313', '30303e'])]
    #[TestWith(['prophoto-rgb', '222222', '3d4253'])]
    #[TestWith(['rec2020', '0d0d0d', '272837'])]
    #[TestWith(['xyz', '615755', '807985'])]
    #[TestWith(['xyz-d50', '5a5863', '767a99'])]
    #[TestWith(['xyz-d65', '615755', '807985'])]
    public function testUpstreamColorFunctionValues(string $space, string $gray, string $mixed): void
    {
        $html = file_get_contents(self::WPT.'color-valid-color-function.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_value\("color", `color\(\$\{colorSpace\} ([^`]+)\)`/',
            $html, $cases);
        self::assertCount(34, $cases[1]);
        $accepted = 0;
        foreach ($cases[1] as $arguments) {
            $input = 'color('.$space.' '.$arguments.')';
            $hex = match ($arguments) {
                '0% 0% 0%', '0 0 0 / 1', '0 0 0 / 110%', '0 0 0 / 300%', 'none none none',
                '50% -160 160', '50% -200 200', '-200 -200 -200' => '000000',
                'calc(NaN) 0 0', 'calc(0 / 0) 0 0' => '000000',
                'calc(50%) 50% 0.5' => Color::parse('color('.$space.' .5 .5 .5)'),
                '10% 10% 10%' => $gray,
                '.2 .2 25%' => $mixed,
                '200 200 200', '200 200 200 / 200', '200% 200% 200%', '200% 200% 200% / 200%' => 'ffffff',
                default => null,
            };
            self::assertSame($hex, Color::parse($input), $input);
            if ($hex !== null) {
                ++$accepted;
            }
        }
        self::assertSame(17, $accepted);
    }

    public function testInvalidUpstreamColorFunctionSyntax(): void
    {
        $html = file_get_contents(self::WPT.'color-invalid-color-function.html');
        self::assertIsString($html);
        $groups = explode('for (const colorSpace of XYZ_SPACES)', $html);
        self::assertCount(2, $groups);
        $spaces = [
            ['srgb', 'srgb-linear', 'display-p3', 'display-p3-linear', 'a98-rgb', 'prophoto-rgb', 'rec2020'],
            ['xyz', 'xyz-d50', 'xyz-d65'],
        ];
        foreach ($groups as $index => $group) {
            preg_match_all('/test_invalid_value\("color", `(color\([^`]+\))`/', $group, $templates);
            self::assertCount(13, $templates[1]);
            foreach ($spaces[$index] as $space) {
                foreach ($templates[1] as $case) {
                    $input = str_replace('${colorSpace}', $space, $case);
                    self::assertNull(Color::parsePaint($input), $input);
                }
                self::assertNull(Color::parsePaint($space.'(0 0 0)'));
            }
        }
        preg_match_all('/test_invalid_value\("color", "([^"]+)"/', $html, $literals);
        self::assertCount(13, $literals[1]);
        foreach ($literals[1] as $input) {
            self::assertNull(Color::parse($input), $input);
        }
    }
}
