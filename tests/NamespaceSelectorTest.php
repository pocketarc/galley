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

final class NamespaceSelectorTest extends TestCase
{
    #[TestWith(['*|unknown', []])]
    #[TestWith(['*|p', ['a', 'b', 'c', 'd']])]
    #[TestWith(['*|P', ['a', 'e', 'f']])]
    #[TestWith(['*|P[id]', ['a', 'e', 'f']])]
    #[TestWith(['|p', ['b', 'd']])]
    #[TestWith(['|P', ['e']])]
    #[TestWith(['|*', ['b', 'd', 'e']])]
    #[TestWith(['*|* > |p', ['b', 'd']])]
    #[TestWith(['* |p', ['b', 'd']])]
    #[TestWith(['*/*x*/|/**/p', ['a', 'b', 'c', 'd']])]
    #[TestWith(['|/**/p + *|p', ['c']])]
    #[TestWith(['*|p:not(|*)', ['a', 'c']])]
    #[TestWith(['*|p:has(+ |p)', ['a', 'c']])]
    #[TestWith(['*|p:is(|p, #c)', ['b', 'c', 'd']])]
    #[TestWith(['*|p:nth-child(2 of |*)', ['d']])]
    #[TestWith(['*|p:first-of-type', ['a', 'b', 'c']])]
    #[TestWith(['*|p:last-of-type', ['a', 'c', 'd']])]
    #[TestWith(['*|p:only-of-type', ['a', 'c']])]
    #[TestWith(['|p:nth-last-of-type(2)', ['b']])]
    #[TestWith([':is(*|p, |/**/ p)', ['a', 'b', 'c', 'd']])]
    public function testNamespaceSelectorsMatchTheExpectedElements(string $source, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><div id=host><p id=a></p></div>');
        $host = $document->getElementById('host');
        self::assertNotNull($host);
        foreach ([
            'b' => [null, 'p'],
            'c' => ['urn:x', 'x:p'],
            'd' => [null, 'p'],
            'e' => [null, 'P'],
            'f' => ['urn:x', 'x:P'],
        ] as $id => [$namespace, $name]) {
            $element = $document->createElementNS($namespace, $name);
            $element->id = $id;
            $host->append($element);
        }
        $elements = Selector::parse($source)->elements($document);
        self::assertSame($expected, array_column(iterator_to_array($elements), 'id'));
    }

    public function testUpstreamSiblingPositionsCountEachNamespaceSeparately(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/nth-of-type-namespace.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html);
        $container = $document->getElementById('container');
        self::assertNotNull($container);
        self::assertSame(2, preg_match_all('/appendSpansNS\(container, "([^"]+)"\)/', $html, $matches));
        $targets = [];
        foreach ([null, ...$matches[1]] as $namespace) {
            for ($i = 1; $i <= 100; ++$i) {
                $span = $namespace === null ? $document->createElement('span') : $document->createElementNS($namespace, 'span');
                $container->append($span);
                if ($i === 100) {
                    $span->setAttribute('test-span', '');
                    $targets[] = $span;
                }
            }
        }
        $paper = new Paper();
        $styles = new Stylesheet($document, $paper);
        foreach ($targets as $target) {
            self::assertSame('008000', $styles->properties($target, $paper)['color']);
        }
        self::assertSame($targets, iterator_to_array(Selector::parse('*|span:nth-of-type(100)')->elements($document)));
    }

    #[TestWith(['*|*', [0, 0, 0, 0]])]
    #[TestWith(['|*', [0, 0, 0, 0]])]
    #[TestWith(['*|p', [0, 0, 0, 1]])]
    #[TestWith(['|p', [0, 0, 0, 1]])]
    #[TestWith(['*|p:has(> *|span[|title])', [0, 0, 1, 2]])]
    #[TestWith(['*|*:not(|p)::after', [0, 0, 0, 2]])]
    public function testNamespacePrefixesDoNotAddSpecificity(string $source, array $expected): void
    {
        self::assertSame($expected, Selector::parse($source)->specificity);
    }

    #[TestWith(['*|'])]
    #[TestWith(['|'])]
    #[TestWith(['*| p'])]
    #[TestWith(['| *'])]
    #[TestWith(['*||p'])]
    #[TestWith(['p||p'])]
    #[TestWith(['|.x'])]
    #[TestWith(['*|#x'])]
    #[TestWith(['*|p|p'])]
    #[TestWith(['html|p'])]
    #[TestWith([':has(> html|*)'])]
    public function testInvalidNamespaceSelectorsAreRejected(string $source): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selector::parse($source);
    }

    public function testFeatureQueriesRecognizeOnlySupportedNamespaceForms(): void
    {
        $rules = '<style>@supports selector(*|p) and selector(|*) {p{color:green}}'
            .'@supports selector(html|p) {p{color:red}}</style>';
        self::assertSame(Pdf::html('<p style="color:green">Order</p>')->output(), Pdf::html($rules.'<p>Order</p>')->output());
    }

    public function testNamespacedSelectorsMatchThePrintedReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/namespace-selectors-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/namespace-selectors-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testNamedNamespacesRemainUnsupported(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@namespace h "http://www.w3.org/1999/xhtml"; h|p{color:red}</style><p>Order</p>');
    }
}
