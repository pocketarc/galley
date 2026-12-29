<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class StructuralSelectorTest extends TestCase
{
    #[TestWith(['p:first-child', 'AD'])]
    #[TestWith(['p:last-child', 'DE'])]
    #[TestWith(['p:only-child', 'D'])]
    #[TestWith(['p:first-of-type', 'ACDE'])]
    #[TestWith(['p:last-of-type', 'BCDE'])]
    #[TestWith(['p:only-of-type', 'CDE'])]
    #[TestWith(['p:nth-child(odd)', 'ABDE'])]
    #[TestWith(['p:nth-last-child(2)', 'BC'])]
    #[TestWith(['p:nth-of-type(even)', 'B'])]
    #[TestWith(['p:nth-last-of-type(2)', 'A'])]
    #[TestWith(['p:first-child:last-of-type', 'D'])]
    #[TestWith(['p:nth-child(n + 2):nth-last-of-type(-n+1)', 'BCE'])]
    #[TestWith(['p.note:nth-of-type(2)', 'B'])]
    #[TestWith([':first-of-type.note', 'DE'])]
    #[TestWith(['P/**/:NTH-CHILD(3N/**/+/**/0).note#b, .note:only-child', 'BD'])]
    public function testPositionsCountElementSiblingsUnderEachParent(string $selector, string $expected): void
    {
        $body = '<div>text<!--x--><p>A</p><span></span><p class=note id=b>B</p><br></div>'
            .'<div><br><p>C</p><div><p class=note>D</p>text</div></div>'
            .'<div><br><span></span><p class=note>E</p></div>';
        self::assertSame($expected, $this->selected($selector, $body));
    }

    public function testNestedGroupsKeepIndependentCountsInBothDirections(): void
    {
        $body = '<p>A</p><div><p>B</p><p>C</p><p>D</p></div><p>E</p>';
        self::assertSame('CE', $this->selected('p:nth-of-type(2)', $body));
        self::assertSame('AC', $this->selected('p:nth-last-of-type(2)', $body));
    }

    #[TestWith(['-2n + 5', 'ACE'])]
    #[TestWith(['-2n + 10', 'BDF'])]
    #[TestWith(['3n-5', 'AD'])]
    #[TestWith(['2n-6', 'BDF'])]
    #[TestWith(['+0002N + 03', 'CE'])]
    #[TestWith(['+/**/n', 'ABCDEF'])]
    #[TestWith(['+/**//**/N+3', 'CDEF'])]
    #[TestWith(["\t-n\f+ 2\n", 'AB'])]
    #[TestWith(['0n+3', 'C'])]
    #[TestWith(['-0n-2', ''])]
    #[TestWith(['0', ''])]
    #[TestWith(['-2147483648', ''])]
    #[TestWith(['-2147483648n+1', 'A'])]
    #[TestWith(['2147483647n-2147483648', ''])]
    #[TestWith(['3n-2147483648', 'AD'])]
    public function testOnlyPositiveResultsForNonnegativeNMatch(string $expression, string $expected): void
    {
        $body = '<p>A</p><p>B</p><p>C</p><p>D</p><p>E</p><p>F</p>';
        self::assertSame($expected, $this->selected('p:nth-child('.$expression.')', $body));
    }

    public function testPositionsIncludeTheRootAndImplicitHeadAndIgnoreTextAndComments(): void
    {
        $html = '<style>html:only-child {font-size:20px} body:nth-child(2) {color:navy}'
            .'p:nth-last-child(2) {color:green}</style>text<!--x--><p>A</p><style></style>';
        $flow = Flow::read($html, new Paper());
        self::assertSame(20, $flow->fontSizePx);
        [$page] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame(['000080', '008000'], array_column($page, 'color'));
    }

    public function testEachPseudoClassCountsOnceInTheCascade(): void
    {
        $css = 'p:only-child {color:red} p.note {color:blue}'
            .'p:only-of-type {padding-left:20px} p.note {padding-left:12px}'
            .'p:nth-child(1):nth-child(1) {padding-right:6px} p.note {padding-right:10px}'
            .'p:first-child:last-child {width:100px} #line {width:80px}';
        $html = '<style>'.$css.'</style><p class=note id=line>X</p>';
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $styles = new Stylesheet($document, new Paper());
        $style = $styles->properties($document->querySelector('p'), new Paper());
        self::assertSame('0000ff', $style['color']);
        self::assertSame(12, $style['padding-left']);
        self::assertSame(6, $style['padding-right']);
        self::assertSame(80, $style['width']);
    }

    public function testAClauseInAnInactiveGroupStillChecksTheMatchedElement(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS property on <span>');
        Pdf::html('<style media="screen">.note:last-child {width:1px}</style><span class=note>X</span>');
    }

    #[TestWith(['p:root()'])]
    #[TestWith(['p:only-child()'])]
    #[TestWith(['p:first-childdiv'])]
    #[TestWith(['p:nth-child'])]
    #[TestWith(['p:nth-child ()'])]
    #[TestWith([':nth-child(1)div'])]
    #[TestWith(['p:nth-child(2)/**/div'])]
    #[TestWith(['p:nth-child(1 of .note)'])]
    #[TestWith(['p:nth-child(n,2)'])]
    #[TestWith(['p:nth-child(+ n)'])]
    #[TestWith(['p:nth-child(+ /**/n)'])]
    #[TestWith(['p:nth-child(+/**/ n)'])]
    #[TestWith(['p:nth-child(+/**/2n)'])]
    #[TestWith(['p:nth-child(-/**/n+3)'])]
    #[TestWith(['p:nth-child(2/**/n)'])]
    #[TestWith(['p:nth-child(odd)foo'])]
    #[TestWith(['p:nth-last-child()'])]
    #[TestWith(['p:nth-of-type(2.5n)'])]
    #[TestWith(['p:nth-last-of-type(calc(2))'])]
    #[TestWith(['p:nth-child(2147483648n)'])]
    #[TestWith(['p:nth-child(-2147483649n)'])]
    #[TestWith(['p:nth-child(n + 2147483648)'])]
    #[TestWith(['p:nth-child(n - 2147483649)'])]
    public function testInvalidSelectorsFailEvenWhenUnused(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector');
        Pdf::html('<style>@media screen { div, '.$selector.' {color:red} }</style>X');
    }

    public function testOrderKeepsItsRowNumbersAfterTheBreak(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/structural-selectors-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 17', 'Books'], array_column($pages[0], 'text'));
        self::assertSame(['Paper', 'Pens', 'Ink', 'Total 42'], array_column($pages[1], 'text'));
        self::assertEquals(new Rectangle('000080', 10, 10, 160, 20), $pages[0][0]);
        self::assertSame('ffffff', $pages[0][1]->color);
        self::assertSame(22, $pages[0][2]->leftPx);
        self::assertEquals(new Rectangle('eeeeff', 10, 10, 160, 20), $pages[1][0]);
        self::assertEquals(new Rectangle('eeeeff', 10, 50, 160, 20), $pages[1][3]);
        self::assertSame([10, 10, 10, 10, 22, 93.2], array_column($pages[1], 'leftPx'));
    }

    private function selected(string $selector, string $body): string
    {
        $html = '<!doctype html><style>'.$selector.' {color:red}</style>'.$body;
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $paper = new Paper();
        $styles = new Stylesheet($document, $paper);
        $selected = '';
        foreach ($document->querySelectorAll('p') as $element) {
            if ($styles->properties($element, $paper)['color'] === 'ff0000') {
                $selected .= $element->textContent;
            }
        }

        return $selected;
    }
}
