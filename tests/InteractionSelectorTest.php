<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Pdf;

final class InteractionSelectorTest extends PaginationTestCase
{
    private const string MARKUP = '<!doctype html><nav id=nav><a href="#fees" id=a>Order</a>'
        .'<a href="/gate" id=b>Gate</a></nav><h2 id=fees>Fees</h2>';

    #[TestWith([':hover'])]
    #[TestWith([':active'])]
    #[TestWith([':focus'])]
    #[TestWith([':focus-visible'])]
    #[TestWith([':focus-within'])]
    #[TestWith([':target'])]
    public function testInteractionSelectorsNeverMatchInPrint(string $source): void
    {
        $document = HTMLDocument::createFromString(self::MARKUP);
        $selector = Selector::parse(strtoupper($source));
        self::assertSame([0, 0, 1, 0], $selector->specificity);
        self::assertSame([], iterator_to_array($selector->elements($document)));
        self::assertSame([], iterator_to_array(Selector::parse('nav:has('.$source.')')->elements($document)));
    }

    #[TestWith(['a:not(:hover, :active, :focus)', ['a', 'b']])]
    #[TestWith([':is(:focus-visible, :local-link)', ['a']])]
    #[TestWith([':where(:focus-within, :heading)', ['fees']])]
    #[TestWith(['nav:has(> :link, :hover)', ['nav']])]
    #[TestWith(['nav:not(:has(:focus)) > :link', ['a', 'b']])]
    #[TestWith(['a:nth-child(2 of :hover, :link)', ['b']])]
    #[TestWith(['a:nth-last-child(1 of :focus)', []])]
    #[TestWith([':target:heading', []])]
    #[TestWith([':heading:target', []])]
    #[TestWith([':active:link', []])]
    #[TestWith([':local-link:hover', []])]
    #[TestWith([':focus-within > a', []])]
    public function testLogicalSelectorsKeepTheOtherAlternatives(string $source, array $expected): void
    {
        $document = HTMLDocument::createFromString(self::MARKUP);
        $elements = Selector::parse($source)->elements($document);
        self::assertSame($expected, array_column(iterator_to_array($elements), 'id'));
    }

    public function testInactiveSelectorsStillContributeSpecificity(): void
    {
        self::assertSame([0, 0, 0, 1], Selector::parse('a:where(:hover)')->specificity);
        self::assertSame([0, 0, 2, 2], Selector::parse('a:link:not(:focus)::after')->specificity);
        $css = '<style>a:is(*, :focus-visible){color:green} nav a{color:red}</style>';
        $body = '<nav><a href>Order</a></nav>';
        self::assertSame(Pdf::html('<style>a{color:green}</style>'.$body)->output(), Pdf::html($css.$body)->output());
    }

    public function testAnInternalLinkDoesNotSelectItsDestination(): void
    {
        $rules = 'a:local-link::after{content:target-text(attr(href))}'
            .'h2:target::before{content:"X"}body:has(:target)::after{content:"Y"}';
        $this->assertPdfPages($rules, '<nav><a href="#fees">Read</a></nav><h2 id=fees>Fees</h2>', ['ReadFeesFees']);
    }

    public function testFeatureQueriesDistinguishSelectorSupportFromHoverInput(): void
    {
        $css = '<style>@supports selector(a:hover){a{color:green}}'
            .'@media (hover){a{color:red}} @media screen{a:focus{color:red}}</style>';
        $body = '<a href>Order</a>';
        self::assertSame(Pdf::html('<style>a{color:green}</style>'.$body)->output(), Pdf::html($css.$body)->output());
    }

    #[TestWith([':hover()'])]
    #[TestWith([':focus-visible(x)'])]
    #[TestWith([':focused'])]
    #[TestWith([':focus-within-x'])]
    #[TestWith([':active_'])]
    #[TestWith([':target-within'])]
    #[TestWith(['::target'])]
    public function testInvalidInteractionSelectorsAreRejected(string $source): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selector::parse($source);
    }

    #[TestWith(['print'])]
    #[TestWith(['screen'])]
    public function testInteractionRulesStillValidateDeclarations(string $media): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS declaration: display:grid.');
        Pdf::html('<style media="'.$media.'">a:hover{display:grid}</style><a href>Order</a>');
    }

    public function testPrintStylesMatchTheReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/interaction-selectors-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/interaction-selectors-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }
}
