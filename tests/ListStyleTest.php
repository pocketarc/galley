<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Pdf;

final class ListStyleTest extends PaginationTestCase
{
    private function rows(string $css, string $html = '<ol><li>AB</ol>'): array
    {
        return array_merge(...$this->pages($html, $css, ''));
    }

    #[TestWith(['list-style', 'valid', 24])]
    #[TestWith(['list-style', 'invalid', 4])]
    #[TestWith(['list-style-position', 'valid', 2])]
    #[TestWith(['list-style-position', 'invalid', 2])]
    public function testUpstreamGrammar(string $name, string $kind, int $count): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-lists/parsing/'.$name.'-'.$kind.'.html';
        $source = file_get_contents($file);
        self::assertIsString($source);
        preg_match_all("/^test_{$kind}_value\\('{$name}', '([^']+)'/m", $source, $cases);
        self::assertCount($count, $cases[1]);
        foreach ($cases[1] as $value) {
            $css = $name.':'.$value;
            $supported = $kind === 'valid' && !preg_match('/url\(|gradient\(/', $value);
            try {
                $this->rows('ol {'.$css.'}');
                self::assertTrue($supported, $css);
            } catch (InvalidArgumentException $error) {
                self::assertFalse($supported, $css.' '.$error->getMessage());
                self::assertStringContainsString('Unsupported CSS declaration', $error->getMessage());
            }
        }
    }

    #[TestWith(['none', ListSymbol::None, 'outside'])]
    #[TestWith(['NoNe InSiDe none', ListSymbol::None, 'inside'])]
    #[TestWith(['none outside square', ListSymbol::Square, 'outside'])]
    #[TestWith(['inSIDE', ListSymbol::Disc, 'inside'])]
    #[TestWith(['"A; B "inside', 'A; B ', 'inside'])]
    #[TestWith(['outside ""', '', 'outside'])]
    public function testShorthandSetsMarkerTypeAndPosition(string $value, string|ListSymbol $type, string $position): void
    {
        $strings = [];
        $css = Tokenizer::prepare('list-style:'.$value.' !important', $strings);
        $items = Declarations::parse($css, strings: $strings);
        self::assertSame([true, true, true], array_column($items, 2));
        $values = array_column($items, 1, 0);
        self::assertEquals(is_string($type) ? GeneratedText::literal($type) : $type, $values['list-style-type']);
        self::assertSame($position, $values['list-style-position']);
        self::assertSame('none', $values['list-style-image']);
    }

    public function testInsideMarkerIsOnFirstLineAndWrappedLinesStartAtContentEdge(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inside-markers-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([
            [['Pack it', 46, 28], ['carefully', 10, 52]],
            [['Check', 70, 28], ['Send', 82, 52]],
        ], $this->lines($pages));
        self::assertSame([], $pages[0][1]->markers);
        self::assertSame(10, $pages[0][0]->markers[0]->leftPx);
        self::assertSame(22, $pages[1][0]->markers[0]->leftPx);
        self::assertSame(10, $pages[1][1]->markers[0]->leftPx);

        $item = ['LI', 'Lbl', ['LBody', 'P']];
        self::assertSame(['Document', ['L', $item, $item, $item]], $this->structure(Pdf::html($html)->output(), [2, 4]));
    }

    public function testFirstLineReservesSpaceForInsideBulletShape(): void
    {
        $css = 'ul {list-style:square inside;width:48px} li::marker {font-size:24px;color:navy}';
        [$bullet, $first, $second] = $this->rows($css, '<ul><li>AB CD</ul>');
        self::assertInstanceOf(Bullet::class, $bullet);
        self::assertSame(ListSymbol::Square, $bullet->symbol);
        self::assertSame('000080', $bullet->bounds->color);
        self::assertSame(89.5, $bullet->bounds->leftPx);
        self::assertSame(9.0, $bullet->bounds->widthPx);
        self::assertSame(['AB', 112, 'CD', 88], [$first->text, $first->leftPx, $second->text, $second->leftPx]);
    }

    public function testListItemsInheritListStylePosition(): void
    {
        $css = 'ol {list-style: upper-roman inside} li:first-child {list-style-position:UNSET}'
            .'li+li {list-style-position:initial} li:last-child {list-style:inherit}';
        [$a, $b, $c] = $this->rows($css, '<ol><li>A<li>B<li type=1>C</ol>');
        self::assertSame([88, 49.6, 88], [$a->markers[0]->leftPx, $b->markers[0]->leftPx, $c->markers[0]->leftPx]);
        self::assertSame('III.', $c->markers[0]->text);
    }

    public function testPositionCrossesInterveningBlocksAndNestedListsKeepTheirType(): void
    {
        $css = 'ol {list-style:upper-alpha inside}';
        [$outer, $bullet, $inner] = $this->rows($css, '<ol><li>X<div><ul><li>Y</ul></div></ol>');
        self::assertSame('A.', $outer->markers[0]->text);
        self::assertSame(ListSymbol::Circle, $bullet->symbol);
        self::assertSame(144, $inner->leftPx);
    }

    public function testLonghandsCompeteSeparatelyWithTheShorthand(): void
    {
        $css = 'ol {list-style-position:inside!important;list-style:upper-alpha;list-style-image:none}'
            .'li:first-child {list-style-type:decimal!important;list-style:square inside}'
            .'li+li {list-style:lower-roman}';
        [$a, $b] = $this->rows($css, '<ol><li>A<li>B</ol>');
        self::assertSame(['1.', 88, 'ii.', 49.6],
            [$a->markers[0]->text, $a->markers[0]->leftPx, $b->markers[0]->text, $b->markers[0]->leftPx]);
        [$c] = $this->rows('ol {list-style-position:inside!important;list-style:upper-alpha;list-style-image:none}');
        self::assertSame('A.', $c->markers[0]->text);
        self::assertSame(88, $c->markers[0]->leftPx);
    }

    #[TestWith(['outside outside', 59.2, 88])]
    #[TestWith(['inside inside', 88, 116.8])]
    #[TestWith(['InSiDe none OUTSIDE', 88, 116.8])]
    #[TestWith(['outside inside none', 59.2, 88])]
    public function testUndefinedPositionNamesUseDecimal(string $value, float $left, float $text): void
    {
        [$line] = $this->rows('ul {list-style:'.$value.'}', '<ul><li>AB</ul>');
        self::assertSame('1.', $line->markers[0]->text);
        self::assertEquals($left, $line->markers[0]->leftPx);
        self::assertEquals($text, $line->leftPx);
    }

    public function testPositionKeywordsPreserveCaseWhenUsedAsStyleNames(): void
    {
        $css = '@counter-style Inside {system:cyclic;symbols:Y} @counter-style inside {system:cyclic;symbols:X}'
            .'ul {list-style:outside Inside} li+li {list-style:inside inside}';
        [$a, $b] = $this->rows($css, '<ul><li>A<li>B</ul>');
        self::assertSame(['Y.', 59.2, 'X.', 88],
            [$a->markers[0]->text, $a->markers[0]->leftPx, $b->markers[0]->text, $b->markers[0]->leftPx]);
    }

    public function testCustomNamesAndPositionKeywords(): void
    {
        $css = '@counter-style outside {symbols:Z} @counter-style Step {system:cyclic;symbols:X}'
            .'ol {list-style:outside outside} li+li {list-style:inside Step none}';
        [$a, $b] = $this->rows($css, '<ol><li>A<li>B</ol>');
        self::assertSame(['Z.', 59.2, 'X.', 88],
            [$a->markers[0]->text, $a->markers[0]->leftPx, $b->markers[0]->text, $b->markers[0]->leftPx]);
    }

    public function testFractionalAdvancesFitExactlyAndWrapOnePixelEarlier(): void
    {
        $css = 'ol {list-style:decimal inside}';
        [$a] = $this->rows($css.'li {width:48px}');
        self::assertSame(['AB', 116.8, 88], [$a->text, $a->leftPx, $a->markers[0]->leftPx]);
        [$marker, $b] = $this->rows($css.'li {width:47px}');
        self::assertSame(['', '1.', 'AB', 88, []], [$marker->text, $marker->markers[0]->text, $b->text, $b->leftPx, $b->markers]);
    }

    public function testMarkersWithoutSpacesRespectBreakOpportunities(): void
    {
        $css = 'li {list-style:"XYZ" inside;width:29px}';
        $this->assertPdfPages($css, '<ol><li>AB</ol>', ['XYZAB']);
        $this->assertPdfPages($css.'li {overflow-wrap:normal}', '<ol><li><wbr>AB</ol>', ['XYZAB']);
        [$first, $second] = $this->rows('li {list-style:"XY" inside;width:29px}');
        self::assertSame(['A', 'B'], [$first->text, $second->text]);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'li {overflow-wrap:normal}</style><ol><li>AB</ol>');
    }

    public function testMarkerOnlyLineBeforeChildBlockAndAfterPageChange(): void
    {
        $css = 'ol {list-style:decimal inside;padding:0}';
        $rules = '@page {size:96px 40px;margin:0} @page:first {size:48px 20px}';
        $html = '<ol><li>ABCDE FG HI JK<li>Okay</ol>';
        $pages = $this->pages($html, $css, $rules);
        self::assertSame([[['', 28.8, 14]], [['ABCDE FG', 0, 14], ['HI JK', 0, 34]], [['Okay', 28.8, 14]]],
            $this->lines($pages));
        $this->assertPdfPages($rules.$css, $html, ['1.', 'ABCDE FGHI JK', '2.Okay']);
        $this->assertPdfPages($css, '<ol><li><p>Pack</p><li><br>Check<li></ol>', ['1.Pack2.Check3.']);
    }

    public function testMarkerOnlyLinePreservesSpacingAndStructureAcrossSheets(): void
    {
        $css = '@page {size:60px 20px;margin:0} ol {list-style:decimal inside;padding:0;letter-spacing:1px;word-spacing:2px}';
        $html = '<html lang="en"><style>'.$css.'</style><ol><li lang="fr"><span lang="en">Pack</span></li></ol>';
        $pages = $this->pages($html, '', '');
        self::assertSame([[['', 32.8, 14]], [['Pack', 0, 14]]], $this->lines($pages));
        self::assertSame('1.', $pages[0][0]->markers[0]->text);
        self::assertSame([], $pages[1][0]->markers);
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody', 'P']]]], $this->structure($pdf, [1, 1]));
    }

    public function testEmptyInsideMarkerUsesNoLineBeforeANamedChildPage(): void
    {
        $css = 'ol {list-style:inside ""} p {page:next} @page next {size:216px 100px;margin:8px}';
        $this->assertPdfPages($css, '<ol><li><p>Pack</p></ol>', ['Pack']);
    }

    public function testAnEmptyInsideMarkerDoesNotChooseTheFirstPageSize(): void
    {
        $css = 'ol {list-style:inside ""} p {page:next} @page next {size:216px 100px;margin:8px}';
        $pdf = Pdf::html('<style>'.$css.'</style><ol><li></li></ol><p>Pack</p>')->output();
        self::assertStringContainsString('/MediaBox [0 0 162.00 75.00]', $pdf);
        self::assertSame(['Document', 'P'], $this->structure($pdf, [1]));
    }

    public function testInsideMarkerUsesTheTransformedGlyphWidth(): void
    {
        $css = 'li {font:20px Helvetica;list-style:"i" inside;text-transform:uppercase;letter-spacing:1px}';
        [$line] = $this->rows($css);
        self::assertSame('I', $line->markers[0]->text);
        self::assertSame('i', $line->markers[0]->original);
        self::assertEqualsWithDelta(93.56, $line->leftPx, 0.001);
        self::assertEqualsWithDelta($line->leftPx, $line->markers[0]->textRightPx(), 0.001);
    }

    public function testInsideBulletWidthIgnoresLetterSpacing(): void
    {
        $css = 'ul {list-style:inside square;letter-spacing:-3px} li::marker {font-size:4px}';
        [$bullet, $text] = $this->rows($css, '<ul><li>AB</ul>');
        self::assertInstanceOf(Bullet::class, $bullet);
        self::assertSame(92, $text->leftPx);
    }

    public function testMarkerPrecedesNamedChildPage(): void
    {
        $css = 'ol {list-style:inside decimal} p {page:next} @page next {size:216px 100px;margin:8px}';
        $this->assertPdfPages($css, '<ol><li><p>Pack</p></ol>', ['1.', 'Pack']);
    }

    public function testIndentAndAlignmentMoveTheWholeFirstLine(): void
    {
        $css = 'ol {list-style:decimal inside;width:96px;text-align:center;text-indent:12px}';
        [$line] = $this->rows($css);
        self::assertSame(118.0, $line->markers[0]->leftPx);
        self::assertSame(146.8, $line->leftPx);
    }

    public function testTabStopsIncludeTheMarkerWidth(): void
    {
        $css = 'ol {list-style:inside decimal}li::marker {font:20px/24px Courier}'
            .'li {font:10px/12px Courier;white-space:pre-wrap;tab-size:4}';
        [$a] = $this->rows($css, "<ol><li>\tAB</ol>");
        self::assertSame([0 => 6.0], $a->tabAdjustments);
    }

    public function testHiddenAndSuppressedMarkersUseNoWidth(): void
    {
        $css = 'ol {list-style:inside decimal} li::marker {content:none} li:last-child::marker {content:"Go "}';
        [$a, $b] = $this->rows($css, '<ol><li>A<li hidden>B<li>C</ol>');
        self::assertSame([88, [], 116.8, 'Go'], [$a->leftPx, $a->markers, $b->leftPx, $b->markers[0]->text]);
    }

    #[TestWith(['list-style:none none none'])]
    #[TestWith(['list-style:none square none'])]
    #[TestWith(['list-style:inside inside outside'])]
    #[TestWith(['list-style:outside outside square'])]
    #[TestWith(['list-style:inside initial'])]
    #[TestWith(['list-style:inside symbols("X") extra'])]
    #[TestWith(['list-style-image:url("item.png")'])]
    #[TestWith(['list-style:inside decimal;width:28px'])]
    #[TestWith(['list-style:inside decimal;width:47px;white-space:nowrap'])]
    #[TestWith(['list-style:inside square;width:15px'])]
    public function testShorthandRejectsImagesAndDuplicateComponents(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>li {'.$css.'}</style><ol><li>AB</ol>');
    }
}
