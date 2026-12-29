<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\AnPlusB;
use PocketArc\Galley\Css\Selector;

final class AnPlusBTest extends TestCase
{
    public function testUpstreamSyntaxExamplesAgainstTheFirstTenPositions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-syntax/anb-parsing.html');
        self::assertIsString($html);
        preg_match_all('/testANB\("([^"]+)", "([^"]+)"\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount(67, $cases);
        foreach ($cases as [, $input, $expected]) {
            $formula = AnPlusB::parse($input);
            if ($expected === 'parse error') {
                self::assertNull($formula, $input);
                continue;
            }
            self::assertNotNull($formula, $input);
            $positions = match ($expected) {
                '2n+1' => [1, 3, 5, 7, 9],
                '2n' => [2, 4, 6, 8, 10],
                '1' => [1],
                '-1', '-n', '-n-5', '-5n-5' => [],
                '5n', '5n-5', '5n+5' => [5, 10],
                'n', 'n-5' => range(1, 10),
                'n+5' => range(5, 10),
                '-n+5' => range(1, 5),
                default => self::fail($expected),
            };
            self::assertSame($positions, array_values(array_filter(range(1, 10), $formula->matches(...))), $input);
        }
    }

    public function testUpstreamSelectorsParseLikeTheirCanonicalForms(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/parsing/parse-anplusb.html');
        self::assertIsString($html);
        preg_match_all("/run_tests_on_anplusb_selector\('([^']+)'\)/", $html, $names);
        preg_match_all("/assert_selector_serializes_to\(source \+ '([^']+)', source \+ '([^']+)'\)/",
            $html, $valid, PREG_SET_ORDER);
        preg_match_all("/assert_invalid_selector\(source \+ '([^']+)'\)/", $html, $invalid);
        self::assertCount(4, $names[1]);
        self::assertCount(12, $valid);
        self::assertCount(16, $invalid[1]);
        foreach ($names[1] as $name) {
            foreach ($valid as [, $input, $expected]) {
                $selector = $name.str_replace('\n', "\n", $input);
                self::assertEquals(Selector::parse($name.$expected), Selector::parse($selector), $selector);
            }
            foreach ($invalid[1] as $input) {
                try {
                    Selector::parse($name.$input);
                    self::fail($name.$input);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($name.$input, $error->getMessage());
                }
            }
        }
    }
}
