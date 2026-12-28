<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\AnPlusB;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;

final class AnPlusBTest extends TestCase
{
    public function testUpstreamSyntaxExamplesAgainstTheFirstTenPositions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-syntax/anb-parsing.html');
        self::assertIsString($html);
        preg_match_all('/testANB\("([^"]+)", "([^"]+)"\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount(67, $cases);
        foreach ($cases as [, $input, $expected]) {
            $page = '<style>@page :nth('.$input.') {background:navy}</style>X';
            $formula = AnPlusB::parse($input);
            if ($expected === 'parse error') {
                self::assertNull($formula, $input);
                try {
                    Flow::read($page, new Paper());
                    self::fail($input);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString(':nth('.$input.')', $error->getMessage());
                }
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
            $flow = Flow::read($page, new Paper());
            $sheets = array_filter(range(1, 10), static fn (int $sheet) => $flow->pageBackgroundFor('', $sheet - 1) === '000080');
            self::assertSame($positions, array_values($sheets), $input);
        }
    }

    public function testEscapedFormulasMatchTheUpstreamSyntaxCases(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-syntax/anb-parsing.html');
        self::assertIsString($html);
        preg_match_all('/testANB\("([^"]+)", "([^"]+)"\);/', $html, $cases, PREG_SET_ORDER);
        $count = 0;
        foreach ($cases as [, $input, $expected]) {
            $escaped = strtr($input, ['odd' => 'o\64 d', 'even' => '\65 ven', 'n' => '\6e ', 'N' => '\4e ']);
            if ($escaped === $input) {
                continue;
            }
            ++$count;
            $selector = ':nth-child('.$escaped.')';
            if ($expected === 'parse error') {
                try {
                    Selector::parse($selector);
                    self::fail($selector);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($selector, $error->getMessage());
                }
            } else {
                self::assertEquals(Selector::parse(':nth-child('.$expected.')'), Selector::parse($selector), $selector);
            }
        }
        self::assertSame(64, $count);
    }

    #[TestWith(['+/**/\6e', 'n'])]
    #[TestWith(['+\6e + 3', 'n+3'])]
    #[TestWith(['2\6e -\35', '2n-5'])]
    #[TestWith(['\2d n+3', '-n+3'])]
    #[TestWith(['\2d \6e -5', '-n-5'])]
    #[TestWith(['\6e \2d  2', 'n-2'])]
    #[TestWith(['-2\6e +3', '-2n+3'])]
    #[TestWith(['n-\31 2', 'n-12'])]
    #[TestWith(['  \4e  - 3', 'n-3'])]
    #[TestWith(['2\6e +1 o\66  p', '2n+1 of p'])]
    #[TestWith(['3\6e +1 o\66.item', '3n+1 of .item'])]
    #[TestWith(['\6e /**/\6f f/**/p', 'n of p'])]
    #[TestWith(['2\6e +1 \6f f :is(.a, .b)', '2n+1 of :is(.a, .b)'])]
    #[TestWith(['2\6e +1 o\66 #id', '2n+1 of #id'])]
    public function testEscapedSiblingPositionsMatchTheirPlainSpellings(string $escaped, string $plain): void
    {
        self::assertEquals(Selector::parse(':nth-child('.$plain.')'), Selector::parse(':nth-child('.$escaped.')'));
    }

    #[TestWith(['\31'])]
    #[TestWith(['\2b n'])]
    #[TestWith(['+ \6e'])]
    #[TestWith(['-/**/\6e'])]
    #[TestWith(['2/**/\6e'])]
    #[TestWith(['2\2d n'])]
    #[TestWith(['n\2b 3'])]
    #[TestWith(['n + \33'])]
    #[TestWith(['n \2d 3'])]
    #[TestWith(['n -\33'])]
    #[TestWith(['\6e \2d  +3'])]
    #[TestWith(['\6e \6f f.item'])]
    #[TestWith(['2 \6f f\61 .item'])]
    #[TestWith(['1 o\66 p'])]
    #[TestWith(['3\6e +1 \6f f'])]
    #[TestWith(['\6e  + 2147483648'])]
    #[TestWith(['\6e -2147483649'])]
    #[TestWith(['+\2d n'])]
    #[TestWith(['\6e \29 .item'])]
    #[TestWith(['2\6e /**/\2d 3'])]
    public function testEscapesCannotSupplyNumbersOrSeparateOperators(string $input): void
    {
        $selector = ':nth-child('.$input.')';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector: '.$selector.'.');
        Selector::parse($selector);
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
        $escapes = ['n' => '\6e ', 'N' => '\4e '];
        foreach ($names[1] as $name) {
            foreach ($valid as [, $input, $expected]) {
                $selector = $name.str_replace('\n', "\n", $input);
                self::assertEquals(Selector::parse($name.$expected), Selector::parse($selector), $selector);
                $escaped = $name.strtr(str_replace('\n', "\n", $input), $escapes);
                self::assertNotSame($selector, $escaped);
                self::assertEquals(Selector::parse($name.$expected), Selector::parse($escaped), $escaped);
            }
            foreach ($invalid[1] as $input) {
                $escaped = strtr($input, $escapes);
                self::assertNotSame($input, $escaped);
                foreach ([$input, $escaped] as $formula) {
                    try {
                        Selector::parse($name.$formula);
                        self::fail($name.$formula);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString($name.$formula, $error->getMessage());
                    }
                }
            }
        }
    }
}
