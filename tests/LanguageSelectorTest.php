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

final class LanguageSelectorTest extends TestCase
{
    #[TestWith(['000'])]
    #[TestWith(['005'])]
    #[TestWith(['007'])]
    #[TestWith(['009'])]
    #[TestWith(['011'])]
    #[TestWith(['013'])]
    #[TestWith(['015'])]
    #[TestWith(['017'])]
    #[TestWith(['019'])]
    public function testUpstreamLanguageSelectors(string $number): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/selectors-4/lang-'.$number.'.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html);
        $style = $document->querySelector('style');
        self::assertNotNull($style);
        self::assertSame(1, preg_match('/(:lang\([^)]+\)) \{ color: (green|red);/', $style->textContent, $match));
        if ($number === '013') {
            $this->expectException(InvalidArgumentException::class);
        }
        $selector = Selector::parse($match[1]);
        $target = $document->querySelector('.test span') ?? $document->querySelector('.test');
        self::assertNotNull($target);
        self::assertSame($match[2] === 'green', in_array($target, iterator_to_array($selector->elements($document)), true));
    }

    public function testTheDocumentLanguageColorsTheWholeUpstreamExample(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/selectors-4/lang-000.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertStringContainsString('/Lang (en-US)', $pdf->output());
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n", $pdf->output());
        self::assertSame(1, substr_count($pdf->output(), ' Tj'));
        self::assertStringContainsString('<'.bin2hex('This should be green').'> Tj', $pdf->output());
    }

    public function testUpstreamSingletonSubtagsCanMatchButCannotBeSkipped(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/selectors-4/lang-singleton-subtag-matching.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html);
        preg_match_all("/querySelectorAll\\('([^']+)'\\)\\.length, (\\d+)/", $html, $cases, PREG_SET_ORDER);
        self::assertCount(10, $cases);
        foreach ($cases as [, $input, $count]) {
            $actual = iterator_to_array(Selector::parse($input)->elements($document));
            self::assertCount(intval($count), $actual, $input);
        }
        $matches = iterator_to_array(Selector::parse(':lang(fr-x)')->elements($document));
        self::assertSame(['fr-x', 'fr-x-standard'], array_map(static fn ($node) => $node->getAttribute('lang'), $matches));
    }

    #[TestWith(['p:lang(EN)', ['a', 'g']])]
    #[TestWith(['p:lang(en-GB)', ['a']])]
    #[TestWith(['p[lang|=en]', ['g']])]
    #[TestWith(['p:lang(fr)', ['b', 'd']])]
    #[TestWith(['p:lang(FR-ca)', ['b', 'd']])]
    #[TestWith(['p:lang(fr-Latn)', ['b', 'd']])]
    #[TestWith(['p:lang("fr-*-CA")', ['b', 'd']])]
    #[TestWith(['p:lang("fr-CA-Latn")', []])]
    #[TestWith(['p:lang("*-CA")', ['b', 'd']])]
    #[TestWith(['p:lang(\*-ca)', ['b', 'd']])]
    #[TestWith(['p:lang(fr-\*)', ['b', 'd']])]
    #[TestWith(['p:lang("")', ['c']])]
    #[TestWith(['p:lang(und)', ['f']])]
    #[TestWith(['p:lang("*")', ['a', 'b', 'd', 'e', 'f', 'g']])]
    #[TestWith(['p:lang("", und)', ['c', 'f']])]
    #[TestWith(['p:lang(fr):lang("*-ca")', ['b', 'd']])]
    #[TestWith(['p:LANG( /**/ Fr , "n\6c " /**/ )', ['b', 'd', 'e']])]
    #[TestWith(['p:lang("en,fr", "fr)", nl)', ['e']])]
    #[TestWith(['p:lang("en_GB")', []])]
    #[TestWith(['section:lang(fr) > p:lang("") + p:lang(fr)', ['d']])]
    #[TestWith(['section:has(> p:lang(nl))', ['s']])]
    #[TestWith(['p:lang(fr) ~ p:lang(nl)', ['e']])]
    #[TestWith([':is(p:lang(fr), #g):not([hidden])', ['b', 'g']])]
    #[TestWith([':nth-last-child(1 of p:lang(fr))', ['d']])]
    #[TestWith(['section:lang(fr) span:lang(FR-ca)', ['span']])]
    public function testMatchingUsesTheNearestDeclaration(string $input, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><html lang=en-GB><body><p id=a></p>'
            .'<section id=s lang=fr-Latn-CA><p id=b><span id=span></span></p><p id=c lang=""></p>'
            .'<p id=d hidden></p><p id=e lang=nl></p></section><p id=f lang=und></p><p id=g lang=en></p>');
        $actual = iterator_to_array(Selector::parse($input)->elements($document));
        self::assertSame($expected, array_column($actual, 'id'));
    }

    public function testUnknownLanguageMatchesAnEmptyRangeOnly(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p id=a></p><p id=b lang></p>');
        self::assertSame([], iterator_to_array(Selector::parse('p:lang("*")')->elements($document)));
        $selector = Selector::parse('p:lang("")');
        self::assertSame(['a', 'b'], array_column(iterator_to_array($selector->elements($document)), 'id'));
        $root = $document->documentElement;
        self::assertNotNull($root);
        $root->setAttribute('lang', 'nl');
        self::assertSame(['b'], array_column(iterator_to_array($selector->elements($document)), 'id'));
    }

    public function testEachListAddsOnePseudoClassToSpecificity(): void
    {
        self::assertSame([0, 0, 1, 1], Selector::parse('p:lang(fr, en, "nl")')->specificity);
        self::assertSame([0, 0, 2, 0], Selector::parse(':lang(fr):lang("*-CA")')->specificity);
        self::assertSame([0, 0, 0, 1], Selector::parse('p:where(:lang(en))')->specificity);
        $html = '<html lang=fr><style>p:lang(en, fr, nl) {color:red} p.item {color:navy}</style><p class=item>Bonjour</p>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame('000080', $lines[0]->color);
    }

    public function testLanguageChangesDrivePrintStylesWithoutChangingThePdfLanguage(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/language-selectors-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Orders', 'Bonjour', 'Ink'], array_column($pages[0], 'text'));
        self::assertSame(['IJs', 'Books'], array_column($pages[1], 'text'));
        self::assertSame(['000000', '000080', '008000'], array_column($pages[0], 'color'));
        self::assertSame(['000080', '000000'], array_column($pages[1], 'color'));
        self::assertSame([10, 22, 10], array_column($pages[0], 'leftPx'));
        self::assertSame('ijs', $pages[1][0]->original);
        self::assertStringContainsString('/Lang (fr-Latn-CA)', Pdf::html($html)->output());
        self::assertCount(1, Pdf::html(str_replace('break-before: page', 'break-before: auto', $html))->papers);
    }

    #[TestWith([':lang'])]
    #[TestWith([':lang()'])]
    #[TestWith([':lang(/**/)'])]
    #[TestWith([':lang(en,)'])]
    #[TestWith([':lang(,en)'])]
    #[TestWith([':lang(en,,fr)'])]
    #[TestWith([':lang(*)'])]
    #[TestWith([':lang(*-CA)'])]
    #[TestWith([':lang(fr-*)'])]
    #[TestWith([':lang(en 0)'])]
    #[TestWith([':lang(en/**/GB)'])]
    #[TestWith([':lang("fr" "en")'])]
    #[TestWith([':lang(en, 0, fr)'])]
    #[TestWith([':lang(:is(en))'])]
    #[TestWith([':lang ("fr")'])]
    public function testInvalidListsFailEvenInScreenStyles(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector');
        Pdf::html('<style media="screen">p'.$selector.' {color:navy}</style><p>Bonjour</p>');
    }
}
