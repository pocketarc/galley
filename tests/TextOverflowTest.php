<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class TextOverflowTest extends PaginationTestCase
{
    private const string SHEET = '@page{size:180px 150px;margin:10px}';
    private const string LABEL = 'p{width:6ch;font-size:20px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}';

    #[TestWith(['hidden'])]
    #[TestWith(['auto'])]
    #[TestWith(['scroll'])]
    #[TestWith(['clip visible'])]
    public function testOnlyOverflowingLinesGetAnEllipsis(string $overflow): void
    {
        $css = self::LABEL.'p{overflow:'.$overflow.'}';
        [[$long, $exact, $short]] = $this->pages('<p>BOX-123456<br>BOX-12<br>OK</p>', $css, self::SHEET);
        self::assertSame('BOX-123456', $long->text);
        self::assertSame(5, $long->ellipsis->offset);
        self::assertSame(60000, $long->ellipsis->advance);
        self::assertNull($exact->ellipsis);
        self::assertNull($short->ellipsis);
    }

    #[TestWith([1])]
    #[TestWith([12])]
    #[TestWith([19])]
    public function testTheFirstCharacterStaysVisibleEvenInANarrowBox(int $width): void
    {
        $css = self::LABEL.'p{width:'.$width.'px}';
        [[$line, $single]] = $this->pages('<p>ABC<br>A</p>', $css, self::SHEET);
        self::assertSame(1, $line->ellipsis->offset);
        self::assertSame(12000, $line->ellipsis->advance);
        self::assertSame(10 + $width, $line->clip->right);
        self::assertNull($single->ellipsis);
    }

    #[TestWith([46, 1, 13340])]
    #[TestWith([47, 2, 26680])]
    public function testThePrefixIsMeasuredWithAProportionalFont(int $width, int $offset, int $advance): void
    {
        $css = self::LABEL.'p{font:20px Helvetica;width:'.$width.'px}';
        [[$line]] = $this->pages('<p>ABCDEFGHIJK</p>', $css, self::SHEET);
        self::assertSame($offset, $line->ellipsis->offset);
        self::assertSame($advance, $line->ellipsis->advance);
        self::assertSame(20000, $line->ellipsis->width);
    }

    public function testTheEllipsisHasTheBlockFontColorAndBaseline(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/ellipsis-print.html');
        self::assertIsString($html);
        [[$first, $second, $line]] = $this->pages($html, '', '');
        self::assertSame('BOX-123456', $first->text);
        self::assertNull($second->ellipsis);
        self::assertSame(10, $line->fontSizePx);
        self::assertSame([0 => 7], $line->riseChanges);
        self::assertSame(10, $line->ellipsis->offset);
        self::assertSame('000080', $line->ellipsis->color);
        self::assertSame(Font::Courier, $line->ellipsis->font->face);
        self::assertSame(20, $line->ellipsis->font->sizePx);
        self::assertStringContainsString("0 Ts\n0 g\n0 Tr\n", Pdf::html($html)->output());
    }

    #[TestWith([4, 2])]
    #[TestWith([5, 4])]
    public function testExpandedLettersStayTogetherBeforeTheEllipsis(int $width, int $offset): void
    {
        $css = self::LABEL.'p{width:'.$width.'ch;text-transform:uppercase}';
        [[$line]] = $this->pages('<p>abßdefgh</p>', $css, self::SHEET);
        self::assertSame('ABSSDEFGH', $line->text);
        self::assertSame('abßdefgh', $line->sourceText());
        self::assertSame($offset, $line->ellipsis->offset);
        $pdf = Pdf::html('<style>'.$css.'</style><p>abßdefgh</p>')->output();
        self::assertStringContainsString("/ActualText <df> >> BDC\n<5353> Tj\nEMC", $pdf);
    }

    #[TestWith(['A&#9;BCDE', 'p{white-space:pre;tab-size:3}', 4, 60000])]
    #[TestWith(['A BCDEF', 'p{word-spacing:2px;letter-spacing:1px}', 4, 54000])]
    #[TestWith(['ABCDEFGHI', 'p{letter-spacing:-2px}', 6, 60000])]
    #[TestWith(['A<span>BCDEFGHIJK</span>', 'p{letter-spacing:10%}span{font-size:10px}', 7, 56000])]
    public function testThePrefixWidthIncludesTabsAndSpacing(string $body, string $css, int $offset, int $advance): void
    {
        [[$line]] = $this->pages('<p>'.$body.'</p>', self::LABEL.$css, self::SHEET);
        self::assertSame($offset, $line->ellipsis->offset);
        self::assertSame($advance, $line->ellipsis->advance);
    }

    public function testLinksAndCopiedTextRemainIntactWithTheEllipsis(): void
    {
        $body = '<p><a href="#">BOX-123456</a></p>';
        $pdf = Pdf::html('<style>'.self::SHEET.self::LABEL.'</style>'.$body, internalLinks: true)->output();
        self::assertStringContainsString('/Rect [7.500000 86.250000 61.500000 105.000000]', $pdf);
        self::assertStringContainsString('/Contents <424f582d313233343536>', $pdf);
        self::assertStringContainsString("<424f582d31> Tj\n3 Tr\n<3233343536> Tj", $pdf);
        self::assertStringContainsString("0 Tr\n/Span << /ActualText () >> BDC", $pdf);
        self::assertStringContainsString("52.50 91.50 Tm <85> Tj", $pdf);
    }

    public function testPageBreaksStayInPlaceWithTheEllipsis(): void
    {
        $css = 'p{font-size:20px;overflow:hidden;white-space:nowrap}';
        $rules = '@page{size:48px 50px;margin:0}@page:first{size:96px 25px}';
        $body = '<p>ABCDEF<br>ABCDEF<br>OK</p>';
        $pages = $this->pages($body, $css.'p{text-overflow:ellipsis}', $rules);
        self::assertSame($this->lines($this->pages($body, $css, $rules)), $this->lines($pages));
        self::assertNull($pages[0][0]->ellipsis);
        self::assertSame(3, $pages[1][0]->ellipsis->offset);
        self::assertNull($pages[1][1]->ellipsis);
    }

    public function testTextOverflowIsLimitedToTheBlocksOwnLines(): void
    {
        $css = 'div{width:6ch;font-size:20px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
            .'p{overflow:hidden}p+p{text-overflow:inherit}';
        $body = '<div>ABCDEFG<p>ABCDEFG</p><p>ABCDEFG</p></div>';
        [[$parent, $child, $inherited]] = $this->pages($body, $css, self::SHEET);
        self::assertSame(5, $parent->ellipsis->offset);
        self::assertNull($child->ellipsis);
        self::assertEquals($parent->ellipsis, $inherited->ellipsis);
    }

    #[TestWith(['p{text-overflow:clip}', false])]
    #[TestWith(['p{text-overflow:initial}', false])]
    #[TestWith(['p{text-overflow:unset}', false])]
    #[TestWith(['p{text-overflow:revert}', false])]
    #[TestWith(['p{text-overflow:var(--missing)}', false])]
    #[TestWith(['p{text-overflow:clip;text-overflow:var(--missing,ElLiPsIs)}', true])]
    #[TestWith(['p{--end:ellipsis;text-overflow:var(--end)!important;text-overflow:clip}', true])]
    #[TestWith(['@layer base{p{text-overflow:ellipsis}}p{text-overflow:revert-layer}', true])]
    public function testTextOverflowIsResolvedByTheCascade(string $rule, bool $visible): void
    {
        [[$line]] = $this->pages('<p>ABCDEFG</p>', self::LABEL.$rule, self::SHEET);
        self::assertSame($visible, $line->ellipsis !== null);
    }

    #[TestWith(['p{text-overflow:clip inherit}'])]
    #[TestWith(['p{text-overflow:initial clip}'])]
    #[TestWith(['p{text-overflow:clipellipsis}'])]
    #[TestWith(['p{text-overflow:fade ellipsis}'])]
    #[TestWith(['p{text-overflow:clip fade(2px)}'])]
    #[TestWith(['@media screen{p{text-overflow:fade}}'])]
    #[TestWith(['span{text-overflow:ellipsis}'])]
    #[TestWith(['body{text-overflow:ellipsis}'])]
    #[TestWith(['@page{text-overflow:ellipsis}'])]
    #[TestWith(['p{overflow:visible}'])]
    #[TestWith(['p{overflow:visible clip}'])]
    public function testUnsupportedValuesAndTargetsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::LABEL.$css.'</style><p><span>ABCDEFG</span></p>');
    }

    public function testGeneratedBlocksRenderAnEllipsis(): void
    {
        $css = self::LABEL.'p::before{display:block;content:"ABCDEFGHI";text-overflow:inherit;overflow:hidden}';
        [[$first, $second]] = $this->pages('<p>OK</p>', $css, self::SHEET);
        self::assertSame(5, $first->ellipsis->offset);
        self::assertNull($second->ellipsis);
    }

    public function testOrdinaryWrappingRemainsUnchangedWithTheEllipsis(): void
    {
        $css = self::LABEL.'p{white-space:normal}';
        [[$first, $last]] = $this->pages('<p>ABCDEF1234</p>', $css, self::SHEET);
        self::assertSame('ABCDEF', $first->text);
        self::assertSame('1234', $last->text);
        self::assertNull($first->ellipsis);
        self::assertNull($last->ellipsis);
    }

    public function testInlinePaintStopsBeforeTheEllipsis(): void
    {
        $css = self::LABEL.'p{text-decoration:underline}';
        [[$line]] = $this->pages('<p><mark>ABCDEF</mark>G</p>', $css, self::SHEET);
        $paint = $line->decorations();
        self::assertEquals([new Rectangle('ffff00', 10, 13, 60, 20)], $paint['background']);
        self::assertEquals([new Rectangle('000000', 10, 30, 72, 1)], $paint['underline']);
    }

    public function testTheLineWidthIncludesTheInsideMarker(): void
    {
        $css = 'ol{list-style:decimal inside;padding:0}li{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}';
        $body = '<ol><li>ABC</li></ol>';
        [[$line]] = $this->pages($body, $css.'li{width:48px}', self::SHEET);
        self::assertSame(38.8, $line->leftPx);
        self::assertSame(1, $line->ellipsis->offset);
        self::assertSame(9600, $line->ellipsis->advance);
        [[$exact]] = $this->pages('<ol><li>AB</li></ol>', $css.'li{width:48px}', self::SHEET);
        self::assertNull($exact->ellipsis);
    }

    public function testTheEllipsisIsSelectedByAFeatureQuery(): void
    {
        $css = self::LABEL.'p{text-overflow:clip}@supports (text-overflow:ellipsis){p{text-overflow:ellipsis}}';
        [[$line]] = $this->pages('<p>ABCDEFG</p>', $css, self::SHEET);
        self::assertSame(5, $line->ellipsis->offset);
    }

    public function testClippingAndTheEllipsisHaveTheSameSourceText(): void
    {
        $label = str_repeat('A', 65535).'99';
        $body = '<p>'.$label.'</p>';
        [[$line]] = $this->pages($body, self::LABEL, self::SHEET);
        self::assertSame($label, $line->sourceText());
        $pdf = Pdf::html('<style>'.self::LABEL.'</style>'.$body)->output();
        self::assertStringContainsString('3 Tr', $pdf);
        self::assertStringContainsString('3939> Tj', $pdf);
    }

    public function testTheEllipsisIsMeasuredAgainstTheAvailableWidthAfterIndentation(): void
    {
        [[$line]] = $this->pages('<p>ABCDEFG</p>', self::LABEL.'p{text-indent:1ch}', self::SHEET);
        self::assertSame(22, $line->leftPx);
        self::assertSame(4, $line->ellipsis->offset);
        self::assertSame(48000, $line->ellipsis->advance);
    }

    public function testTheFullBookmarkLabelRemainsAvailableWithTheEllipsis(): void
    {
        $css = str_replace('p{', 'h1{', self::LABEL);
        $pdf = Pdf::html('<style>'.$css.'</style><h1>BOX-123456</h1>')->output();
        self::assertStringContainsString('/Title <424f582d313233343536>', $pdf);
        self::assertStringContainsString('Tm <85> Tj', $pdf);
    }
}
