<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class LogicalSelectorWptTest extends TestCase
{
    private static function fixture(string $name): string
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/'.$name.'.html');
        self::assertIsString($html);

        return $html;
    }

    private static function checkSelectors(string $name, string $markup, array $expected, array $tags): void
    {
        $html = self::fixture('parsing/parse-'.$name);
        preg_match_all("/test_(?:valid|invalid)_selector\\('([^']+)'/", $html, $matches);
        self::assertCount(count($expected), $matches[1]);
        $document = HTMLDocument::createFromString('<!doctype html>'.$markup);

        foreach ($matches[1] as $index => $original) {
            $source = strtr($original, $tags);
            if ($expected[$index] === null) {
                try {
                    Selector::parse($source);
                    self::fail('Unexpectedly accepted '.$source);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString('Unsupported CSS selector:', $error->getMessage());
                }
                continue;
            }

            $elements = iterator_to_array(Selector::parse($source)->elements($document));
            self::assertSame($expected[$index], array_column($elements, 'id'), $original);
        }
    }

    public function testUpstreamMatchesInsideMain(): void
    {
        $html = self::fixture('is-where-basic');
        $document = HTMLDocument::createFromString($html);
        preg_match_all("/test_selector\\('([^']+)', \\[([^\\]]*)\\]\\);/", $html, $cases, PREG_SET_ORDER);
        self::assertCount(15, $cases);
        foreach ($cases as [, $source, $ids]) {
            $expected = $ids === '' ? [] : explode(', ', $ids);
            $elements = iterator_to_array(Selector::parse($source)->elements($document));
            $actual = [];
            foreach ($elements as $element) {
                if ($element->closest('main') !== null && $element->id !== 'main') {
                    $actual[] = $element->id;
                }
            }
            sort($actual);
            self::assertSame($expected, $actual, $source);
        }
    }

    public function testUpstreamInvalidAlternatives(): void
    {
        $html = self::fixture('is-where-error-recovery');
        $document = HTMLDocument::createFromString($html);
        preg_match_all('/`:\$\{pseudo\}(\([^`]*\))`/', $html, $cases);
        self::assertCount(4, $cases[1]);
        foreach ([':is', ':where'] as $name) {
            foreach ($cases[1] as $index => $args) {
                $selector = Selector::parse($name.$args);
                $elements = iterator_to_array($selector->elements($document));
                self::assertSame($index === 0 ? [] : ['test-div'], array_column($elements, 'id'), $args);
            }
        }
    }

    public function testUpstreamForgivingSyntax(): void
    {
        $html = self::fixture('parsing/parse-is-where');
        preg_match_all('/assert_valid\((true|false), "([^"]+)"/', $html, $cases, PREG_SET_ORDER);
        $count = 0;
        foreach ($cases as [, $strict, $pattern]) {
            if (str_starts_with($pattern, ':host') || str_starts_with($pattern, '::part')) {
                continue;
            }
            foreach ([':is', ':where'] as $name) {
                $source = strtr($pattern, ['{}' => $name, 'bar' => 'p']);
                Selector::parse($source);
                $style = '<style>@supports selector('.$source.') { @page {margin: 0} }</style>';
                self::assertSame($strict === 'true' ? 0 : 48, Pdf::html($style.'X')->paper->marginPx, $source);
                ++$count;
            }
        }
        self::assertSame(30, $count);
        self::assertSame(1, preg_match('/test_invalid_selector\(`([^`]+)`\)/', $html, $invalid));
        $this->expectException(InvalidArgumentException::class);
        Selector::parse($invalid[1]);
    }

    public function testUpstreamNamespaceErrorLeavesThePageReadable(): void
    {
        $html = self::fixture('is-where-error-crash');
        self::assertStringContainsString(bin2hex('Test passes if page does not crash.'), Pdf::html($html)->output());
    }

    #[TestWith(['is'])]
    #[TestWith(['where'])]
    public function testMatchesAnySelectors(string $name): void
    {
        $markup = '<section id=a class="list a b"><p hidden id=first></p></section>'
            .'<ul class="c d"><li hidden id=second></li></ul><p class="e f" id=later></p>'
            .'<span class=e></span><p class="c d f" id=next></p>'
            .'<section class="g h"><div class="i j"><p class="a b"></p><p class="k c d" id=deep></p></div></section>'
            .'<ol><li hidden id=third></li></ol><a id=link></a>';
        self::checkSelectors($name, $markup, [
            ['first', 'second', 'third'],
            [],
            ['link'],
            ['a'],
            ['later'],
            ['next', 'deep'],
        ], []);
    }

    public function testFocusVisibleSelectors(): void
    {
        self::checkSelectors('focus-visible', '<a id=link href>Link</a>', [[], [], []], []);
    }

    public function testNegationSelectors(): void
    {
        $markup = '<html id=root><head id=head></head><body id=body>'
            .'<div id=a class=a disabled><span class=a id=b selected></span><p class=b id=c disabled selected></p>'
            .'<div id=d class=b><article id=e class=d><p id=f class=e></p></article></div>'
            .'<article id=g></article></div><div id=h></div></body></html>';
        self::checkSelectors('not', $markup, [
            ['d', 'h'],
            ['root', 'head', 'body', 'b', 'c', 'e', 'f', 'g'],
            ['root', 'head', 'body', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'],
            [],
            ['root', 'head', 'body', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'],
            [],
            ['a', 'd', 'h'],
            ['a', 'd', 'h'],
            ['root', 'head', 'body', 'a', 'b', 'e', 'f', 'g', 'h'],
            ['root', 'head', 'body', 'a', 'b', 'd', 'e', 'f', 'g', 'h'],
            ['root', 'head', 'body', 'a', 'b', 'c', 'd', 'e', 'f', 'h'],
            ['root', 'head', 'body', 'a', 'c', 'e', 'f', 'g', 'h'],
            ['root', 'head', 'body', 'a', 'b', 'c', 'd', 'e', 'h'],
            null, null, null, null,
            ['root', 'head', 'body', 'a', 'b', 'd', 'e', 'f', 'g', 'h'],
            ['root', 'head', 'body', 'd', 'e', 'f', 'g', 'h'],
            null, null, null, null, null, null, null,
        ], ['button' => 'div', 'foo' => 'div', 'bar' => 'span', '~ c' => '~ article']);
    }

    public function testRelationalSelectors(): void
    {
        $markup = '<html id=root><head id=head></head><body id=body>'
            .'<section id=a class=a><div id=b class=b><a id=c class=c a=b><span id=d class=d></span></a>'
            .'<p class=e id=e></p></div><p id=f class=c></p></section><p id=g class=a></p><p id=h class=b></p>';
        self::checkSelectors('has', $markup, [
            ['root', 'body', 'a', 'b'],
            ['root', 'body'],
            ['root', 'body'],
            ['root', 'body', 'a', 'b'],
            ['root', 'body', 'a', 'b'],
            ['root', 'body', 'a', 'b'],
            [],
            ['root', 'body'],
            ['a'],
            ['a'],
            ['a', 'g'],
            ['g'],
            ['c', 'f'],
            ['b'],
            ['b'],
            ['e'],
            [],
            [],
            ['g'],
            ['a'],
            ['a'],
            ['root', 'body', 'a', 'b', 'c'],
            ['root', 'body', 'a', 'b', 'c'],
            null, null, null, null, null, null,
        ], []);
    }

    #[TestWith(['has-basic', 15])]
    #[TestWith(['has-relative-argument', 35])]
    public function testRelativeSelectorsAgainstUpstreamElementIds(string $file, int $count): void
    {
        $html = self::fixture($file);
        $document = HTMLDocument::createFromString($html);
        preg_match_all("/test_selector_all\\('([^']+)', \\[([^\\]]*)\\]/", $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        foreach ($cases as [, $selector, $ids]) {
            $expected = $ids === '' ? [] : explode(', ', $ids);
            $actual = iterator_to_array(Selector::parse('main '.$selector)->elements($document));
            self::assertSame($expected, array_column($actual, 'id'), $selector);
        }
    }

    public function testIsSpecificityUsesTheStrongestAlternativeEvenWhenItDoesNotMatch(): void
    {
        $document = HTMLDocument::createFromString(self::fixture('is-specificity'));
        $paper = new Paper();
        $styles = new Stylesheet($document, $paper);
        $target = $document->getElementById('target');
        self::assertNotNull($target);
        $properties = $styles->properties($target, $paper);
        self::assertSame(30, $properties['width']);
        self::assertSame(20, $properties['height']);
        self::assertSame(10, $properties['font-size']);
    }

    #[TestWith(['not-specificity'])]
    #[TestWith(['has-specificity'])]
    public function testSpecificityAcrossAllEightCompetingRulePairs(string $file): void
    {
        $html = self::fixture($file);
        self::assertSame(1, preg_match('~<main.*?</main>~s', $html, $main));
        $markup = str_replace('<li></li></p>', '</p><article></article>', $main[0]);
        for ($i = 0; $i < 8; ++$i) {
            preg_match_all('/(main .+?) \{ --t'.$i.':(PASS|FAIL); \}/', $html, $rules, PREG_SET_ORDER);
            self::assertCount(2, $rules);
            $css = '';
            foreach ($rules as [, $selector, $value]) {
                $css .= str_replace(', li,', ', article,', $selector).' {color:'.($value === 'PASS' ? 'green' : 'red').'}';
            }
            $document = HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style>'.$markup);
            $paper = new Paper();
            $styles = new Stylesheet($document, $paper);
            $target = $document->getElementById('div');
            self::assertNotNull($target);
            self::assertSame('008000', $styles->properties($target, $paper)['color'], $css);
        }
    }
}
