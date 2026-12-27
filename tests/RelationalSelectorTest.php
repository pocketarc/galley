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

final class RelationalSelectorTest extends TestCase
{
    #[TestWith(['section:has(.refund)', ['a', 'b']])]
    #[TestWith(['section:has(> .refund)', ['b']])]
    #[TestWith(['section:has(> :heading(2) + p.refund)', ['b']])]
    #[TestWith(['section:has(> div > .refund, + .missing)', ['a']])]
    #[TestWith(['section:has(.refund):has(> [hidden])', ['a']])]
    #[TestWith(['section:has(.refund):has(+ section > p.refund)', ['a']])]
    #[TestWith(['section:has(> h2, > .refund) > h2:has(+ p)', ['returns']])]
    #[TestWith(['section:not(:has(> .refund))', ['a', 'c']])]
    #[TestWith(['section:has(:not(.refund))', ['a', 'b']])]
    #[TestWith(['section:has(~ :empty)', ['a', 'b']])]
    #[TestWith(['section:has(+ :empty)', ['b']])]
    #[TestWith(['section:has(+ section + section)', ['a']])]
    #[TestWith(['section:has(+ section) + section:has(+ section)', ['b']])]
    #[TestWith(['section:has(> h2) :is(h2:has(~ [hidden]), p:has(+ p))', ['orders', 'paper']])]
    #[TestWith(['section:has(.refund) > :where(p:has(+ p), div:has(> p))', ['group', 'paper']])]
    #[TestWith(['section:has(> :is(main > section > div))', ['a']])]
    #[TestWith(['section:has(> p:nth-child(2 of p))', ['b']])]
    #[TestWith(['section:has(> :nth-last-child(1 of .refund))', ['b']])]
    #[TestWith(['section:nth-child(2 of :has(.refund))', ['b']])]
    #[TestWith(['section:nth-last-child(1 of :has(> [hidden]), :empty)', ['c']])]
    #[TestWith(['section:HAS(/**/>/**/p[title="(,)"])', ['b']])]
    #[TestWith([':scope:has(> body > main)', ['root']])]
    #[TestWith([':has(:scope)', []])]
    #[TestWith(['section:has(:is(:scope .refund))', ['a', 'b']])]
    #[TestWith([':has(> body):has(main) > body > main:has(> section:empty)', ['main']])]
    #[TestWith(['section:has(section)', []])]
    #[TestWith(['section:has(> h2/**/+/**/div .refund) + section', ['b']])]
    #[TestWith(['section:has(:where(:has(.x), p))', ['a', 'b']])]
    #[TestWith(['section:has(:is(p:has(.x)))', []])]
    public function testRelativePathsAndIndependentConditions(string $source, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><html id=root><body><main id=main>'
            .'<section id=a><h2 id=orders>Orders</h2><div id=group><p class=refund>Books</p></div>'
            .'<p hidden>Draft</p></section> <!-- --> '
            .'<section id=b><h2 id=returns>Returns</h2><!-- --><p id=paper title="(,)" class=refund>Paper</p>'
            .'<p>Ink</p></section><section id=c></section></main>');
        $elements = iterator_to_array(Selector::parse($source)->elements($document));
        self::assertSame($expected, array_column($elements, 'id'));
    }

    #[TestWith([':has(*)', [0, 0, 0, 0]])]
    #[TestWith(['section:has(> h2, .refund, + #next)', [0, 1, 0, 1]])]
    #[TestWith([':has(.a + .b > p):has(#c)', [0, 1, 2, 1]])]
    #[TestWith([':where(:has(#item))', [0, 0, 0, 0]])]
    #[TestWith([':has(:where(#item), :is(.a, p) > p)', [0, 0, 1, 1]])]
    #[TestWith([':nth-child(n of section:has(> p.item))', [0, 0, 2, 2]])]
    public function testTheStrongestPathSetsSpecificity(string $selector, array $rank): void
    {
        self::assertSame($rank, Selector::parse($selector)->specificity);
    }

    public function testRelativesDependOnTheCurrentDocument(): void
    {
        $selector = Selector::parse('section:has(+ section > p)');
        $document = HTMLDocument::createFromString('<!doctype html><section id=a></section><section id=b><p></p></section>');
        self::assertSame(['a'], array_column(iterator_to_array($selector->elements($document)), 'id'));
        $paragraph = $document->querySelector('p');
        self::assertNotNull($paragraph);
        $paragraph->remove();
        self::assertSame([], iterator_to_array($selector->elements($document)));
    }

    public function testTheRefundStartsANewPageAndStylesBothHeadings(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/relational-selectors-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Orders', 'Books'], array_column($pages[0], 'text'));
        self::assertSame(['Returns', 'Paper', 'Ink'], array_column($pages[1], 'text'));
        self::assertSame(['008000', '000000'], array_column($pages[0], 'color'));
        self::assertSame(['000080', '000000', '000000'], array_column($pages[1], 'color'));
        self::assertSame([10, 22], array_column($pages[0], 'leftPx'));
        self::assertSame([10, 10, 10], array_column($pages[1], 'leftPx'));
        self::assertCount(1, Pdf::html(str_replace('break-before: page', 'break-before: auto', $html))->papers);
    }

    #[TestWith([':has(> )'])]
    #[TestWith([':has(> > p)'])]
    #[TestWith([':has(p +)'])]
    #[TestWith([':has(+ p, )'])]
    #[TestWith([':has(, > p)'])]
    #[TestWith([':has(p,,span)'])]
    #[TestWith([':has(p, :hovered)'])]
    #[TestWith([':has(:has(.x))'])]
    #[TestWith([':has(:not(:has(*)))'])]
    #[TestWith([':has(:nth-child(2 of :has(.x)))'])]
    #[TestWith([':has(p::before)'])]
    #[TestWith([':has(/**/)'])]
    #[TestWith([':has(div/**/p)'])]
    public function testUnsupportedPathsFailEvenInScreenStyles(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector');
        Pdf::html('<style media="screen">section'.$selector.' {color:navy}</style><section></section>');
    }
}
