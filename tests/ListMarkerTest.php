<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ListMarkerTest extends PaginationTestCase
{
    private function linesFor(string $css, string $html = '<ol><li>A<li>B</ol>'): array
    {
        $lines = [];
        foreach (TextLayout::pages(Flow::read('<style>'.$css.'</style>'.$html, new Paper())) as $page) {
            foreach ($page as $item) {
                if ($item instanceof TextLine) {
                    $lines[] = $item;
                }
            }
        }

        return $lines;
    }

    public function testNestedNumbersAndAttributesAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/list-markers-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['Pack', 82, 28], ['Box', 154, 52]],
            [['Seal', 154, 28], ['Send', 82, 52]],
        ], $this->lines($pages));
        $lines = array_merge(...$pages);
        $markers = array_map(static fn (TextLine $line) => $line->markers[0], $lines);
        self::assertSame(['3)', '3.1)', '3.2)', 'OK'], array_column($markers, 'text'));
        self::assertSame([46, 94, 94, 46], array_column($markers, 'leftPx'));
        self::assertSame(['000080', '000080', '000080', '008000'], array_column($markers, 'color'));
        self::assertSame(array_fill(0, 4, Font::CourierBold), array_column($markers, 'font'));
        self::assertSame(array_fill(0, 4, Font::Courier), array_column($lines, 'font'));
        self::assertSame(array_fill(0, 4, '000000'), array_column($lines, 'color'));
    }

    public function testLabelKeepsTheItemLanguageWhenTheParagraphChangesLanguage(): void
    {
        $html = '<html lang="en"><style>li::marker {content:"Bonjour "}</style>'
            .'<ol><li lang="fr"><p lang="en">Hello</p></li></ol>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody', 'P']]]], $this->structure($pdf, [2]));
        self::assertMatchesRegularExpression('~/Type /Catalog .* /Lang \(en\)~', $pdf);
        self::assertMatchesRegularExpression('~/S /Lbl /P \d+ 0 R /Lang \(fr\) /K \[.* /MCID 0 ~', $pdf);
        self::assertMatchesRegularExpression('~/S /P /P \d+ 0 R /K \[.* /MCID 1 ~', $pdf);
        self::assertMatchesRegularExpression('~/Lbl << /MCID 0 >> BDC\nBT\n.*<'.bin2hex('Bonjour ').'> Tj~', $pdf);
        self::assertMatchesRegularExpression('~/P << /MCID 1 >> BDC\nBT\n.*<'.bin2hex('Hello').'> Tj~', $pdf);
    }

    #[TestWith(['li::marker {content:"MARKER "}', '<ol><li><ol><li>A</li></ol></li></ol>'])]
    #[TestWith(['ol > li::marker {content:"MARKER "}', '<ul><li><ol><li>A</ol></ul>'])]
    #[TestWith(['ol > li::marker {content:"X"} ul {padding-left:10px}', '<ol><li><ul><li>A</ul></ol>'])]
    #[TestWith(['li::marker {content:"Wide "} li {text-indent:-12px}', '<ol><li>A</ol>'])]
    #[TestWith(['li::marker {content:"X"} li {letter-spacing:-1px;text-indent:-1px}', '<ol><li>A</ol>'])]
    public function testRejectsCustomLabelsThatOverlapAnotherMarkerOrText(string $css, string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Increase the list indentation or adjust the text indent');
        Pdf::html('<style>'.$css.'</style>'.$html);
    }

    public function testIncreasingNestedPaddingAllowsBothLabelsOnTheFirstLine(): void
    {
        $css = 'li::marker {content:"MARKER "} ol ol {padding-inline-start:68px}';
        $html = '<ol><li><ol><li>A</li></ol></li></ol>';
        [$line] = $this->linesFor($css, $html);
        [$outer, $inner] = $line->markers;
        self::assertSame(['MARKER', 'MARKER'], array_column($line->markers, 'text'));
        self::assertSame($outer->baselinePx, $inner->baselinePx);
        self::assertLessThan($inner->leftPx, $outer->textRightPx());
        self::assertLessThan($line->leftPx, $inner->textRightPx());
        $pdf = Pdf::html('<style>'.$css.'</style>'.$html)->output();
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody',
            ['L', ['LI', 'Lbl', ['LBody', 'P']]],
        ]]]], $this->structure($pdf, [3]));
    }

    public function testEmptyAttributeDoesNotEmitAnEmptyPdfLabel(): void
    {
        $html = '<style>li::marker {content:attr(title)}</style><ol><li>A<li title="">B</ol>';
        $item = ['LI', ['LBody', 'P']];
        self::assertSame(['Document', ['L', $item, $item]], $this->structure(Pdf::html($html)->output(), [2]));
    }

    public function testSpecificityAndIndependentCascades(): void
    {
        self::assertSame([0, 1, 1, 3], Selector::parse('ol > li#x:first-child::MARKER')->specificity);
        self::assertSame([0, 0, 0, 1], Selector::parse('::marker')->specificity);
        $css = 'li::marker,li::before {content:"A"} #x::marker {content:"B";color:red}'
            .'@media print {li:first-child::marker {color:navy!important}}'
            .'@media screen {li::marker {content:none!important}} ::marker {content:"C"}';
        [$a, $b] = $this->linesFor($css, '<p>X</p><ol><li id="x">Y<li>Z</ol>');
        self::assertSame([], $a->markers);
        self::assertSame('AY', $b->text);
        self::assertSame('B', $b->markers[0]->text);
        self::assertSame('000080', $b->markers[0]->color);
    }

    public function testNormalKeepsTheNumberAndClearsThePrefixAndSuffix(): void
    {
        $css = 'li::marker,li::before,li::after {content:"X"} li::after,li::marker,li::before {content:normal}';
        $this->assertPdfPages($css, '<ol><li>A<li>B</ol>', ['1.A2.B']);
    }

    public function testMarkerReadsBeforeThePrefixAndDoesNotEnterTheRunningTitle(): void
    {
        $css = '@page { @top-left { content:string(item) } } li {string-set:item counter(list-item) "/" content()}'
            .'li::marker {content:"[" counter(list-item) "] "} li::before {counter-increment:list-item 2;content:counter(list-item)}';
        $this->assertPdfPages($css, '<ol><li>A<li>B</ol>', ['[1]3A[4]6B1/A']);
    }

    public function testMarkerUsesTheItemsFontAsItsParentAndCanIncreaseLineHeight(): void
    {
        $css = 'li {font-size:20px;color:green} li::marker {font:italic bold 150%/40px serif; color:currentColor}';
        [$line, $next] = $this->linesFor($css);
        $marker = $line->markers[0];
        self::assertSame(20, $line->fontSizePx);
        self::assertSame(30, $marker->fontSizePx);
        self::assertSame(Font::TimesBoldItalic, $marker->font);
        self::assertSame('008000', $marker->color);
        self::assertSame($line->baselinePx, $marker->baselinePx);
        self::assertSame(40, $next->baselinePx - $line->baselinePx);
    }

    public function testBulletUsesItsOwnSizeAndColor(): void
    {
        $page = $this->pages('<ul><li>A</ul>', '::marker {font-size:32px;color:navy}')[0];
        self::assertInstanceOf(Bullet::class, $page[0]);
        self::assertSame(12, $page[0]->bounds->widthPx);
        self::assertSame('000080', $page[0]->bounds->color);
        self::assertSame('000000', $page[1]->color);
        self::assertSame(16, $page[1]->fontSizePx);
    }

    #[TestWith(['letter-spacing', -3.0, 0.0])]
    #[TestWith(['word-spacing', 0.0, -3.0])]
    public function testSmallBulletsUseTheirOwnLineHeightWithoutTextSpacing(string $property, float $letter, float $word): void
    {
        $css = 'ul {'.$property.':-3px} li::marker {font-size:4px;line-height:40px}';
        $html = '<ul><li>A B<li>C D</ul>';
        [$bullet, $first, , $second] = $this->pages($html, $css, '')[0];
        self::assertInstanceOf(Bullet::class, $bullet);
        self::assertSame(1.5, $bullet->bounds->widthPx);
        self::assertSame(40, $second->baselinePx - $first->baselinePx);
        self::assertSame($letter, $first->letterSpacingPx);
        self::assertSame($word, $first->wordSpacingPx);
        $pdf = Pdf::html('<style>'.$css.'</style>'.$html)->output();
        self::assertSame(2, substr_count($pdf, '0.562500 0 0 0.562500 '));
    }

    public function testSmallTextLabelsStillRequirePositiveCharacterAdvances(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('positive advance');
        Pdf::html('<style>ul {letter-spacing:-3px} li::marker {font-size:4px;content:"XY"}</style><ul><li>A</ul>');
    }

    public function testOnlyWinningVisibleContentExpands(): void
    {
        $css = '::marker {content:attr(title)} li:first-child::marker {content:"0"}';
        $html = '<ul><li title="Café">A<li hidden title="Café">B<li style="display:block" title="Café">C</ul>';
        $this->assertPdfPages($css, $html, ['0AC']);
    }

    public function testNormalNoneAndExplicitTextOnAnUnmarkedList(): void
    {
        $css = 'li::marker {content:none} li:first-child::marker {content:NORMAL} li:last-child::marker {content:"* "}';
        [$a, $b, $c] = $this->linesFor($css, '<ol><li>A<li>B<li type=none>C</ol>');
        self::assertSame('1.', $a->markers[0]->text);
        self::assertSame([], $b->markers);
        self::assertSame('*', $c->markers[0]->text);
        self::assertTrue($c->markers[0]->spaceAfter);
    }

    public function testMissingTypedAttributeRestoresTheNormalMarker(): void
    {
        $css = 'li::marker {content:"Old";content:attr(title raw-string)}';
        [$a, $b] = $this->linesFor($css, '<ol><li>A<li title="X ">B</ol>');
        self::assertSame('1.', $a->markers[0]->text);
        self::assertSame('X', $b->markers[0]->text);
    }

    #[TestWith([1])]
    #[TestWith([-1])]
    public function testSingleCharacterLabelEndsAtTheItemEvenWithLetterSpacing(int $spacing): void
    {
        $css = 'li {letter-spacing:'.$spacing.'px} li::marker {content:"X"} li+li::marker {content:"X "}';
        [$first, $second] = $this->linesFor($css);
        $label = $first->markers[0];
        self::assertFalse($label->spaceAfter);
        self::assertSame(78.4, $label->leftPx);
        self::assertEqualsWithDelta($first->leftPx, $label->textRightPx(), 0.001);
        $spaced = $second->markers[0];
        self::assertTrue($spaced->spaceAfter);
        self::assertEqualsWithDelta(19.2 + $spacing, $second->leftPx - $spaced->leftPx, 0.001);
        self::assertEqualsWithDelta(9.6, $spaced->textRightPx() - $spaced->leftPx, 0.001);
        $this->assertPdfPages($css, '<ol><li>A<li>B</ol>', ['XAXB']);
    }

    public function testQuotedSpacesAreLiteralAndNoSeparatorIsAdded(): void
    {
        $css = 'li::marker {content:"X"} li+li::marker {content:" X  "}';
        [$a, $b] = $this->linesFor($css);
        self::assertFalse($a->markers[0]->spaceAfter);
        self::assertSame(78.4, $a->markers[0]->leftPx);
        self::assertTrue($b->markers[0]->spaceAfter);
        self::assertSame(' X ', $b->markers[0]->text);
        self::assertSame(49.6, $b->markers[0]->leftPx);
        $this->assertPdfPages($css, '<ol><li>A<li>B</ol>', ['XA XB']);
    }

    public function testQuotesAndCustomCounterStylesUseTheOriginatingItem(): void
    {
        $css = '@counter-style steps {system:fixed; symbols:"Go" "End"}'
            .'li::marker {quotes:"(" ")"; content:open-quote counter(list-item, steps) close-quote " "}';
        $this->assertPdfPages($css, '<ol reversed><li>A<li>B</ol>', ['(End)A(Go)B']);
    }

    #[TestWith(['li::marker', 'margin-left:1px', 'margin-left'])]
    #[TestWith(['li::marker', 'display:block', 'display'])]
    #[TestWith(['li::marker', 'word-spacing:1px', 'word-spacing'])]
    #[TestWith(['li::before,li::marker', 'counter-increment:x', 'counter-increment'])]
    #[TestWith(['li::marker,li::after', 'background:red', 'background-color'])]
    public function testUnsupportedDeclarationNamesTheMarker(string $selectors, string $declaration, string $property): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Galley does not support {$property} on ::marker.");
        Pdf::html('<style>'.$selectors.' {'.$declaration.'}</style><ol><li>A</ol>');
    }

    #[TestWith(['li:marker {content:"X"}'])]
    #[TestWith(['li::marker::before {content:"X"}'])]
    #[TestWith(['li::before::marker::marker {content:"X"}'])]
    #[TestWith(['li:has(::marker) {color:red}'])]
    #[TestWith(['li::marker {content:counter(page)}'])]
    #[TestWith(['li::marker {content:"two\a lines"}'])]
    #[TestWith(['li::marker {content:"Café"}'])]
    #[TestWith(['li::marker {content:"This label is too wide"}'])]
    public function testUnsupportedRulesAndContent(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><ol><li>A</ol>');
    }
}
