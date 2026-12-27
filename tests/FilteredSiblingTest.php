<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FilteredSiblingTest extends TestCase
{
    #[TestWith(['nth-child-of-compound-selector', [0, 7]])]
    #[TestWith(['nth-last-child-of-compound-selector', [6, 12]])]
    #[TestWith(['nth-child-of-nesting', [1, 5, 9]])]
    #[TestWith(['nth-last-child-of-nesting', [1, 5, 9]])]
    public function testUpstreamSelectorsMatchTheExpectedParagraphs(string $file, array $indices): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/'.$file.'.html');
        self::assertIsString($source);
        $document = HTMLDocument::createFromString($source);
        $style = $document->querySelector('style');
        self::assertNotNull($style);
        self::assertSame(1, preg_match('/^(p?:nth-[^{]+) \{/m', $style->textContent, $match));
        $paragraphs = iterator_to_array($document->querySelectorAll('p'));
        $expected = array_map(static fn (int $index) => $paragraphs[$index], $indices);
        self::assertSame($expected, iterator_to_array(Selector::parse($match[1])->elements($document)));
        $escaped = str_replace(' of ', ' \6f \66  ', $match[1]);
        self::assertNotSame($match[1], $escaped);
        self::assertSame($expected, iterator_to_array(Selector::parse($escaped)->elements($document)));
    }

    public function testEscapedPositionsCountOnlyMatchingItems(): void
    {
        $base = __DIR__.'/../proof/fixtures/escaped-positions-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['+ Apples', 'Note', 'Pears', '+ Plums / Last', 'Total'], array_column($lines, 'text'));
        self::assertSame(['000080', '000000', '008000', '000080', '000000'], array_column($lines, 'color'));
    }

    public function testEscapedFiltersPreserveSpecificityInFeatureQueries(): void
    {
        $selector = 'p:nth-child(2\6e +1 \6f f #first,.item)';
        self::assertSame([0, 1, 1, 1], Selector::parse($selector)->specificity);
        $html = '<style>p{color:red}@supports selector('.$selector.'){'.$selector.'{color:navy}p.item{color:red}}</style>'
            .'<section><p class=item>Apples</p><p class=item>Pears</p></section>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['000080', 'ff0000'], array_column($lines, 'color'));
    }

    public function testUpstreamRejects21InvalidFiltersAndAcceptsOneValidFilterThatMatchesNothing(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/nth-of-invalid.html');
        self::assertIsString($source);
        preg_match_all('/(div:nth-[^{]+?) \{/', $source, $selectors);
        self::assertCount(22, $selectors[1]);
        self::assertContains('div:nth-last-child(even of even)', $selectors[1]);
        $document = HTMLDocument::createFromString($source);
        foreach ($selectors[1] as $selector) {
            if ($selector === 'div:nth-last-child(even of even)') {
                self::assertSame([], iterator_to_array(Selector::parse($selector)->elements($document)));
                continue;
            }
            try {
                Selector::parse($selector);
                self::fail($selector);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('Unsupported CSS selector', $error->getMessage());
            }
        }
    }

    #[TestWith([':nth-child(2 of .item)', ['b', 'f']])]
    #[TestWith(['.item:nth-child(2)', ['a']])]
    #[TestWith([':nth-last-child(2 of .item)', ['c', 'e']])]
    #[TestWith([':nth-child(even of .item, [title])', ['b', 'd', 'f']])]
    #[TestWith([':nth-child(even of p.item:not([hidden]))', ['c', 'f']])]
    #[TestWith([':nth-last-child(odd of p.item:not([hidden]))', ['a', 'd', 'f']])]
    #[TestWith([':nth-child(n of #missing)', []])]
    #[TestWith([':nth-child(0 of .item)', []])]
    #[TestWith([':nth-child(odd of .item):nth-last-child(-n+2 of .item)', ['c', 'e']])]
    #[TestWith([':nth-child(n of .item):nth-child(2 of p)', ['b', 'f']])]
    #[TestWith(['p:nth-child(1 of :not(.item))', []])]
    #[TestWith(['p:nth-child(1 of p + p)', ['b']])]
    #[TestWith(['section > :nth-last-child(1 of section > p + p, .item + div)', ['d', 'x']])]
    #[TestWith([':nth-child(2 of .item) ~ :nth-child(3 of .item)', ['c']])]
    #[TestWith([':nth-last-child(1 of section) > :nth-child(n of :is(.item, div))', ['e', 'x', 'f']])]
    #[TestWith([':nth-last-child(1 of :nth-child(odd of .item))', ['c', 'e']])]
    #[TestWith([':nth-child(1 of :nth-last-child(even of .item))', ['a', 'e']])]
    #[TestWith([':nth-child(1 of [title="),of("])', ['b']])]
    #[TestWith([':nth-child(1 of :heading(1, 2))', ['h']])]
    #[TestWith([':nth-child(1 of :root)', ['r']])]
    #[TestWith([':nth-child(1 of :scope > body)', ['body']])]
    #[TestWith([':nth-last-child(1 of [hidden])', ['b']])]
    #[TestWith([':nth-child(2/**/oF/**/p)', ['b', 'f']])]
    #[TestWith([':Nth-CHILD(+n - 1 Of.item)', ['a', 'b', 'c', 'd', 'e', 'f']])]
    #[TestWith([':nth-child(1 of[title])', ['b']])]
    #[TestWith([':nth-child(1 of/**/東京, [title])', ['b']])]
    #[TestWith([':nth-child(2 of:not([hidden]))', ['body', 'a', 'south', 'x']])]
    #[TestWith([':nth-child(-n+2 of section > p.item) + :nth-last-child(n of p, div)', ['b', 'c', 'x']])]
    public function testSiblingPositions(string $input, array $ids): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><html id=r><body id=body>'
            .'<section><h2 id=h>Orders</h2><p id=a class=item></p><p id=b class=item hidden title="),of("></p>'
            .'<p id=c class=item></p><!-- --><p id=d class=item></p></section>'
            .'<section id=south><p id=e class=item></p><div id=x></div><p id=f class=item></p></section>');
        $actual = iterator_to_array(Selector::parse($input)->elements($document));
        self::assertSame($ids, array_column($actual, 'id'));
    }

    #[TestWith([':nth-child(3 of *)', [0, 0, 1, 0]])]
    #[TestWith(['p:nth-last-child(1 of p.item, #missing)', [0, 1, 1, 1]])]
    #[TestWith([':nth-child(2 of :where(#a, .item))', [0, 0, 1, 0]])]
    #[TestWith([':where(:nth-child(2 of #a))', [0, 0, 0, 0]])]
    #[TestWith([':not(:nth-last-child(1 of #a, .b), .c)', [0, 1, 1, 0]])]
    #[TestWith([':nth-child(1 of div > p.item, p):nth-last-child(2 of [hidden])', [0, 0, 4, 2]])]
    #[TestWith([':nth-child(1 of :nth-child(n of p + p))', [0, 0, 2, 2]])]
    public function testSpecificity(string $input, array $rank): void
    {
        self::assertSame($rank, Selector::parse($input)->specificity);
    }

    public function testTheMostSpecificEntryCountsEvenWhenAnotherEntryMatches(): void
    {
        $html = '<style>:nth-child(2 of .item, #missing) {color:navy}'
            .'p.item.item {color:green}</style><p class=item>Books</p><p class=item>Paper</p>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['008000', '000080'], array_column($page, 'color'));
    }

    public function testTheSameSelectorCanBeReusedAfterTheTreeChanges(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p id=a></p><p id=b></p>');
        $selector = Selector::parse(':nth-last-child(1 of p:not([hidden]))');
        self::assertSame(['b'], array_column(iterator_to_array($selector->elements($document)), 'id'));
        $last = $document->getElementById('b');
        self::assertNotNull($last);
        $last->setAttribute('hidden', '');
        self::assertSame(['a'], array_column(iterator_to_array($selector->elements($document)), 'id'));
    }

    public function testFilteredCountsContinueAcrossThePageBreak(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/filtered-siblings-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Orders', 'Books', 'Paper'], array_column($pages[0], 'text'));
        self::assertSame(['Ink', 'Pens'], array_column($pages[1], 'text'));
        self::assertEquals(new Rectangle('eeeeff', 10, 50, 140, 20), $pages[0][2]);
        self::assertEquals(new Rectangle('eeeeff', 10, 30, 140, 20), $pages[1][1]);
        self::assertSame('000080', $pages[1][2]->color);
        self::assertCount(1, Pdf::html(str_replace('break-before: page', 'break-before: auto', $html))->papers);
    }

    public function testFiltersShareTheNestingLimitWithLogicalSelectors(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p></p>');
        $input = str_repeat(':nth-child(1 of :is(', 32).'p'.str_repeat('))', 32);
        self::assertSame(['p'], array_column(iterator_to_array(Selector::parse($input)->elements($document)), 'localName'));
        $this->expectException(InvalidArgumentException::class);
        Selector::parse(':nth-last-child(1 of '.$input.')');
    }

    #[TestWith([':nth-child(1of .item)'])]
    #[TestWith([':nth-child(n ofp)'])]
    #[TestWith([':nth-child(n ofé)'])]
    #[TestWith([':nth-last-child(1 of東京)'])]
    #[TestWith([':nth-child(n of p,)'])]
    #[TestWith([':nth-child(n of ,p)'])]
    #[TestWith([':nth-child(n of p,,div)'])]
    #[TestWith([':nth-child(n of > p)'])]
    #[TestWith([':nth-child(n of p +)'])]
    #[TestWith([':nth-child(n of .item, :unknown)'])]
    #[TestWith([':nth-last-child(n of :is(.item, .extra)'])]
    #[TestWith([':nth-last-child(n of ::before)'])]
    #[TestWith([':nth-last-of-type(n of *)'])]
    #[TestWith([':nth-child(1 o/**/f p)'])]
    public function testInvalidFiltersFailEvenInScreenStyles(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector');
        Pdf::html('<style media="screen">'.$selector.' {color:navy}</style><p>Orders</p>');
    }
}
