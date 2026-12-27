<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DirectionSelectorTest extends PaginationTestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/selectors/dir-selector-';

    public function testTheUpstreamDirectionSelectorPaintsAllThreeSquaresGreen(): void
    {
        $html = file_get_contents(self::WPT.'white-space-001.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 480, 48), Font::TimesRoman);
        self::assertCount(1, $pdf->papers);
        self::assertSame(3, substr_count($pdf->output(), '0.000000 0.501961 0.000000 rg'));
        self::assertSame(3, substr_count($pdf->output(), '75.00 75.00 re f'));
    }

    public function testDirectionSelectorsMatchTheUpstreamQueries(): void
    {
        $html = file_get_contents(self::WPT.'querySelector.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        preg_match_all('/assert_equals\(document\.querySelector\("([^"]+)"\), (\w+)\)/', $html, $valid, PREG_SET_ORDER);
        self::assertCount(26, $valid);
        foreach ($valid as [, $input, $id]) {
            $selector = Selector::parse(strtr($input, ['\n' => "\n", '\t' => "\t"]));
            $matched = iterator_to_array($selector->elements($document), false);
            self::assertSame($id, $matched[0]->id ?? 'null', $input);
        }
        preg_match_all('/assert_throws_dom.*?document\.querySelector\("([^"]+)"\)/', $html, $invalid);
        self::assertCount(3, $invalid[1]);
        foreach ($invalid[1] as $input) {
            try {
                Selector::parse($input);
                self::fail($input);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString(':dir(', $error->getMessage());
            }
        }
    }

    public function testAutomaticDirectionFollowsTheUpstreamChanges(): void
    {
        $html = file_get_contents(self::WPT.'auto.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $nodes = [];
        foreach ($document->querySelectorAll('[id]') as $element) {
            $nodes[$element->id] = $element;
        }
        $selectors = ['ltr' => Selector::parse(':dir(ltr)'), 'rtl' => Selector::parse(':dir(rtl)')];
        preg_match_all('/^test_directionality\("[^"]+", (\w+), "(ltr|rtl)"\);/m', $html, $cases, PREG_SET_ORDER);
        self::assertCount(22, $cases);
        foreach ($cases as $index => [, $id, $expected]) {
            switch ($index) {
                case 10:
                    $nodes['div1_1']->textContent = "\u{05ea}";
                    break;
                case 12:
                    $nodes['div1_1']->setAttribute('dir', 'ltr');
                    break;
                case 14:
                    $nodes['div1_1']->textContent = 'a';
                    break;
                case 16:
                    $nodes['div2_1']->remove();
                    break;
                case 17:
                    $nodes['div3_1']->setAttribute('dir', '');
                    break;
                case 18:
                    $nodes['div3']->appendChild($nodes['div3_1']);
                    break;
                case 19:
                    $nodes['div4_1_1']->textContent = "\u{05ea}";
                    break;
            }
            foreach ($selectors as $direction => $selector) {
                $matches = iterator_to_array($selector->elements($document), false);
                self::assertSame($direction === $expected, in_array($nodes[$id], $matches, true), $id);
            }
        }
    }

    #[TestWith(['ltr'])]
    #[TestWith(['LtR'])]
    #[TestWith(['&#x4c;tR'])]
    #[TestWith(['l&#116r'])]
    #[TestWith(['auto'])]
    #[TestWith(['AuTo'])]
    public function testExplicitAndAutomaticLeftToRightTextMatchesTheDefault(string $value): void
    {
        $body = '<html lang=en><head><title>Title</title></head><body><h2>Order</h2><p>123 <span>A</span><br>B</p>';
        $html = preg_replace('/<(html|head|title|body|h2|p|span|br)\b/', '<$1 dir="'.$value.'"', $body);
        self::assertSame(Pdf::html($body)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['<p dir>ABC 123</p>'])]
    #[TestWith(['<p dir="">A</p>'])]
    #[TestWith(['<p dir=" ltr">A</p>'])]
    #[TestWith(['<p dir="LTR ">A</p>'])]
    #[TestWith(['<p dir=abc>A</p>'])]
    #[TestWith(['<html dir=rtl><p>A</p>'])]
    #[TestWith(['<p>A</p><head dir=RTL>'])]
    #[TestWith(['<span hidden dir="r&#116;l">A</span>'])]
    #[TestWith(['<p dir="auto">123 <span hidden>&#1514;</span>A</p>'])]
    #[TestWith(['<p dir="AUTO">123 <i hidden>&#x627;</i>A</p>'])]
    public function testRightToLeftAndInvalidDirectionsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Galley supports only left-to-right text. Use dir="ltr" or dir="auto" with left-to-right text.');
        Pdf::html($html);
    }

    #[TestWith(['123'])]
    #[TestWith(['123 <b>A</b><i hidden>&#1514;</i>'])]
    #[TestWith(['123 <i dir=ltr hidden>&#1514;</i>A'])]
    #[TestWith(['<span dir=auto>123</span>A'])]
    public function testDirectionUsesTheFirstStrongCharacter(string $body): void
    {
        $style = '<style>p:dir(ltr){color:navy}p:dir(rtl){color:red}</style>';
        self::assertSame(Pdf::html('<p style="color:navy">'.$body.'</p>')->output(),
            Pdf::html($style.'<p dir=auto>'.$body.'</p>')->output());
    }

    #[TestWith(['p:DIR( lTr )', ['a', 'b', 'c']])]
    #[TestWith(['p:dir(/**/LTR/**/)', ['a', 'b', 'c']])]
    #[TestWith(['p:dir(auto)', []])]
    #[TestWith(['p:dir(--other)', []])]
    #[TestWith(['p:dir(左)', []])]
    #[TestWith(['p:dir(ltrβ)', []])]
    #[TestWith(['p:not(:DIR(/**/-é/**/))', ['a', 'b', 'c']])]
    #[TestWith(['p:dir(ltr):dir(rtl)', []])]
    #[TestWith(['p[dir=ltr]', ['b']])]
    #[TestWith(['p[dir=ltr s]', []])]
    #[TestWith(['p[dir=LTR s]', ['b']])]
    #[TestWith(['p:dir(ltr):not([dir])', ['a']])]
    #[TestWith(['p:nth-child(2 of :dir(ltr))', ['b']])]
    #[TestWith(['p:has(+ p:dir(ltr))', ['a', 'b']])]
    #[TestWith(['section:lang(en):dir(ltr) > p:is(:dir(rtl), [dir=auto])', ['c']])]
    public function testSelectorsUseTheHtmlDirection(string $query, array $expected): void
    {
        $html = '<section dir=ltr lang=en><p id=a>A</p><p id=b dir=LTR>B</p><p id=c dir=auto>C</p></section>';
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $matched = iterator_to_array(Selector::parse($query)->elements($document), false);
        self::assertSame($expected, array_map(static fn ($node) => $node->id, $matched));
    }

    #[TestWith([':dir'])]
    #[TestWith([':dir (ltr)'])]
    #[TestWith([':dir(ltr rtl)'])]
    #[TestWith([':dir(l/**/tr)'])]
    #[TestWith([':dir(12)'])]
    #[TestWith([':dir(*)'])]
    #[TestWith([":dir(\u{a0}ltr)"])]
    #[TestWith([":dir(ltr\u{2003})"])]
    #[TestWith([':dir("ltr")'])]
    #[TestWith([':not(:dir())'])]
    public function testInvalidDirectionSelectorsFail(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p'.$selector.'{color:red}</style><p>A</p>');
    }

    public function testNestedSelectorsKeepTheirSpecificity(): void
    {
        self::assertSame([0, 0, 1, 1], Selector::parse('p:dir(ltr)')->specificity);
        self::assertSame([0, 0, 2, 1], Selector::parse('p:dir(ltr):not(:dir(rtl))')->specificity);
        self::assertSame([0, 0, 0, 1], Selector::parse('p:where(:dir(ltr))')->specificity);
        $css = 'p:dir(ltr){color:navy}p{color:red}p:where(:dir(ltr)){color:green}';
        self::assertSame('000080', $this->pages('<p>A</p>', $css)[0][0]->color);
    }

    public function testDirectionSelectorsWorkWithGeneratedText(): void
    {
        $css = 'p:dir(ltr)::before{content:attr(dir) " "}p:dir(rtl)::after{content:" B"}';
        $this->assertPdfPages($css, '<p dir=LTR>A</p>', ['LTR A']);
    }
}
