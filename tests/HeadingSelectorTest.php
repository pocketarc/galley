<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class HeadingSelectorTest extends TestCase
{
    public function testUpstreamValidAndInvalidHeadingSelectors(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/parsing/parse-heading.html');
        self::assertIsString($source);
        preg_match_all("/test_(valid|invalid)_selector\\('([^']+)'\\)/", $source, $cases, PREG_SET_ORDER);
        self::assertCount(28, $cases);
        $document = HTMLDocument::createFromString('<!doctype html><h1 id=a></h1><h2 id=b></h2><p id=c></p><h6 id=d></h6>');
        $valid = [
            ':heading' => ['a', 'b', 'd'],
            ':heading(2)' => ['b'],
            ':heading(99999)' => [],
            ':heading(0)' => [],
            ':heading(0, 1, 2)' => ['a', 'b'],
            ':heading(0, 1, 2, 3, 4, 5, 6, 7, 8, 9)' => ['a', 'b', 'd'],
            ':heading(-1)' => [],
            'h1:heading' => ['a'],
            'h1:heading(1)' => ['a'],
            'h1:heading(2)' => [],
        ];
        foreach ($cases as [, $type, $selector]) {
            if ($type === 'valid') {
                $elements = iterator_to_array(Selector::parse($selector)->elements($document));
                self::assertSame($valid[$selector], array_column($elements, 'id'), $selector);
                unset($valid[$selector]);
                continue;
            }
            try {
                Selector::parse($selector);
                self::fail($selector);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('Unsupported CSS selector', $error->getMessage());
            }
        }
        self::assertSame([], $valid);
    }

    public function testUpstreamMatchesIncludingNestedHeadingsAndNonHeadingElements(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/heading.html');
        self::assertIsString($source);
        $document = HTMLDocument::createFromString($source);
        $elements = $document->querySelectorAll('[data-expect-match]');
        self::assertCount(14, $elements);
        preg_match_all('/\{args: \[([^\]]+)\], match: \[([^\]]*)\]\}/', $source, $cases, PREG_SET_ORDER);
        self::assertCount(12, $cases);
        $expected = [':heading' => ['1', '2', '3', '4', '5', '6']];
        foreach ($cases as [, $arguments, $matches]) {
            $selector = ':heading('.str_replace("'", '', $arguments).')';
            $expected[$selector] = $matches === '' ? [] : explode(', ', $matches);
        }
        foreach ($expected as $selector => $levels) {
            $matches = [];
            foreach ($elements as $element) {
                if (in_array($element->getAttribute('data-expect-match'), $levels, true)) {
                    $matches[] = $element;
                }
            }
            self::assertSame($matches, iterator_to_array(Selector::parse($selector)->elements($document)), $selector);
        }
    }

    public function testPrefixedHeadingsMatchOnlyInTheHtmlNamespace(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/heading-prefixed.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('/const xhtml = "([^"]+)"/', $source, $namespace));
        $document = HTMLDocument::createFromString($source);
        $host = $document->getElementById('host');
        self::assertNotNull($host);
        $headings = [];
        for ($level = 1; $level <= 6; ++$level) {
            $host->append($document->createElementNS('urn:other', 'h:h'.$level));
            $heading = $document->createElementNS($namespace[1], 'h:h'.$level);
            $host->append($heading);
            $headings[] = $heading;
            $selector = Selector::parse(':heading('.$level.')');
            self::assertSame([$heading], iterator_to_array($selector->elements($document)));
        }
        self::assertSame($headings, iterator_to_array(Selector::parse(':heading')->elements($document)));
    }

    #[TestWith([':HeAdInG( +0001 , /**/ 2 , -2, 0, 2 )', ['a', 'b'], [0, 0, 1, 0]])]
    #[TestWith([':heading:heading(2, 3):heading(3, 4)', ['c'], [0, 0, 3, 0]])]
    #[TestWith([':heading(1):heading(2)', [], [0, 0, 2, 0]])]
    #[TestWith(['h2:heading(1, 2).note#b', ['b'], [0, 1, 2, 1]])]
    #[TestWith([':heading(2) + p', ['d'], [0, 0, 1, 1]])]
    #[TestWith([':is(:heading(1, 3), .note):not([hidden])', ['a', 'c'], [0, 0, 2, 0]])]
    #[TestWith([':where(:heading(1,2)) ~ :heading:last-child', ['c'], [0, 0, 2, 0]])]
    #[TestWith([':heading(7, 0, -1, 9999999999999999999999)', [], [0, 0, 1, 0]])]
    #[TestWith([':is(p, :heading(2n))', ['d'], [0, 0, 0, 1]])]
    public function testMatchingAndSpecificity(string $input, array $expected, array $specificity): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><h1 id=a></h1><h2 id=b class=note hidden></h2>'
            .'<p id=d></p><h3 id=c></h3>');
        $selector = Selector::parse($input);
        self::assertSame($specificity, $selector->specificity);
        self::assertSame($expected, array_column(iterator_to_array($selector->elements($document)), 'id'));
    }

    public function testHeadingLevelsUseTheHtmlTagRegardlessOfBookmarkSettings(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/heading-selectors-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Orders', 'North', '12 books'], array_column($pages[0], 'text'));
        self::assertSame(['South', '7 books'], array_column($pages[1], 'text'));
        self::assertSame([10, 22, 34], array_column($pages[0], 'leftPx'));
        self::assertSame([22, 34], array_column($pages[1], 'leftPx'));
        self::assertSame(['000080', '000080', '008000'], array_column($pages[0], 'color'));
        self::assertSame(['000080', '008000'], array_column($pages[1], 'color'));
        self::assertSame(4, $pages[1][0]->bookmark?->level);
        self::assertSame('H2', $pages[1][0]->role->name);
        $single = str_replace('break-before: page', 'break-before: auto', $html);
        self::assertCount(1, Pdf::html($single)->papers);
    }

    public function testLargeIntegersDoNotOverflowOrChangeTheOtherLevels(): void
    {
        $selector = ':heading('.str_repeat('9', 5000).', +'.str_repeat('0', 5000).'2)';
        $document = HTMLDocument::createFromString('<!doctype html><h1></h1><h2></h2>');
        $elements = iterator_to_array(Selector::parse($selector)->elements($document));
        self::assertSame(['h2'], array_column($elements, 'localName'));
    }

    #[TestWith([':heading(,1)'])]
    #[TestWith([':heading(1,)'])]
    #[TestWith([':heading(1,,2)'])]
    #[TestWith([':heading(1 2)'])]
    #[TestWith([':heading(1e0)'])]
    #[TestWith([':heading(+ 2)'])]
    #[TestWith([':heading(+/**/1)'])]
    #[TestWith([':heading(1/**/2)'])]
    #[TestWith([':heading("1")'])]
    #[TestWith([':heading (1)'])]
    #[TestWith([':heading-level(1)'])]
    public function testInvalidSelectorsFailEvenOutsidePrintMedia(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$selector.' { color:navy }</style><h1>Orders</h1>');
    }
}
