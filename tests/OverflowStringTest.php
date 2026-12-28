<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class OverflowStringTest extends PaginationTestCase
{
    private const string SHEET = '@page{size:200px 150px;margin:10px}';
    private const string LABEL = 'p{font-size:20px;width:6ch;overflow:hidden;white-space:nowrap}';
    private const string BODY = '<p>BOX-123456</p>';

    #[TestWith(['clip', null])]
    #[TestWith(['ellipsis', "\x85"])]
    #[TestWith(['""', ''])]
    #[TestWith(['"-"', '-'])]
    #[TestWith(['"marker string"', 'marker string'])]
    public function testTextOverflowAcceptsTheValidParsingExamples(string $value, ?string $expected): void
    {
        foreach (['text-overflow:'.$value, '--end:'.$value.';text-overflow:var(--end)'] as $declaration) {
            [[$line]] = $this->pages(self::BODY, self::LABEL.'p{'.$declaration.'}', self::SHEET);
            self::assertSame($expected, $line->ellipsis?->text);
        }
    }

    #[TestWith(['auto'])]
    #[TestWith(['clip ellipsis clip'])]
    #[TestWith(['"marker string" clip clip'])]
    public function testTextOverflowRejectsTheInvalidParsingExamples(string $value): void
    {
        foreach (['text-overflow:'.$value, '--end:'.$value.';text-overflow:var(--end)'] as $declaration) {
            try {
                $this->pages(self::BODY, self::LABEL.'p{'.$declaration.'}', self::SHEET);
                self::fail($declaration);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('text-overflow:'.$value, $error->getMessage());
            }
        }
    }

    #[TestWith(['clip'])]
    #[TestWith(['ellipsis'])]
    #[TestWith(['inherit'])]
    #[TestWith(['revert-layer'])]
    #[TestWith(['MiXeD'])]
    #[TestWith(['a  b'])]
    public function testQuotedKeywordsAreLiteralText(string $literal): void
    {
        $css = self::LABEL.'p{text-transform:uppercase;text-overflow:"'.$literal.'"}';
        [[$line]] = $this->pages(self::BODY, $css, self::SHEET);
        self::assertSame($literal, $line->ellipsis->text);
    }

    #[TestWith(['A\A  \A B', 'A B'])]
    #[TestWith(['A\D \A B', 'A B'])]
    #[TestWith(['A\C B', 'A B'])]
    #[TestWith(['A\200b\A B', 'AB'])]
    #[TestWith(['A\A \200b B', 'AB'])]
    public function testLineBreaksInTheMarkerCollapseEvenInPreformattedText(string $value, string $expected): void
    {
        $css = self::LABEL.'p{white-space:pre;text-overflow:"'.$value.'"}';
        [[$line]] = $this->pages(self::BODY, $css, self::SHEET);
        self::assertSame($expected, $line->ellipsis->text);
    }

    #[TestWith([40, 2, 40])]
    #[TestWith([42, 0, 36])]
    #[TestWith([41, -2, 32])]
    public function testAnEmptyMarkerHidesPartialLettersWithoutAddingAGap(int $width, int $spacing, int $visible): void
    {
        $css = self::LABEL.'p{width:'.$width.'px;letter-spacing:'.$spacing.'px;text-decoration:underline;text-overflow:""}';
        [[$line]] = $this->pages('<p><mark>ABCDEFG</mark></p>', $css, self::SHEET);
        self::assertSame(3, $line->ellipsis->offset);
        self::assertSame($visible * 1000, $line->ellipsis->advance);
        self::assertSame(0, $line->ellipsis->width);
        self::assertEquals([new Rectangle('000000', 10, 30, $visible, 1)], $line->decorations()['underline']);
        self::assertEquals([new Rectangle('ffff00', 10, 13, $visible, 20)], $line->decorations()['background']);
    }

    public function testAnEmptyMarkerRestoresVisibleTextOnTheNextLine(): void
    {
        $css = self::SHEET.self::LABEL.'p{width:42px;text-overflow:""}';
        $pdf = Pdf::html('<style>'.$css.'</style><p>ABCDEFG<br>OK</p>')->output();
        self::assertStringContainsString("<414243> Tj\n3 Tr\n<4445464720> Tj\n0 Tr\n", $pdf);
        self::assertStringNotContainsString('/ActualText ()', $pdf);
        self::assertStringContainsString('Tm <4f4b> Tj', $pdf);
    }

    public function testMarkerSpacingUsesTheBlockFont(): void
    {
        $css = self::LABEL.'p{width:66px;word-spacing:2px;letter-spacing:1px;text-overflow:"x y"}span{font-size:10px}';
        $body = '<p><span>ABCDEFGHIJKLM</span></p>';
        [[$line]] = $this->pages($body, $css, self::SHEET);
        self::assertSame(3, $line->ellipsis->offset);
        self::assertSame(21000, $line->ellipsis->advance);
        self::assertSame(40000, $line->ellipsis->width);
        $pdf = Pdf::html('<style>'.self::SHEET.$css.'</style>'.$body)->output();
        self::assertStringContainsString("23.25 91.50 Tm 1.500000 Tw 0.750000 Tc <7820> Tj\n0 Tw\n0 Tc\n<79> Tj", $pdf);
    }

    #[TestWith([1, '""'])]
    #[TestWith([22, '"long"'])]
    public function testTheFirstLetterStaysInPlaceWhenTheMarkerIsTooWide(int $width, string $marker): void
    {
        $css = self::LABEL.'p{width:'.$width.'px;overflow:clip;text-overflow:'.$marker.'}';
        [[$line]] = $this->pages(self::BODY, $css, self::SHEET);
        self::assertSame(1, $line->ellipsis->offset);
        self::assertSame(12000, $line->ellipsis->advance);
        self::assertSame(10 + $width, $line->clip->right);
    }

    #[TestWith([41, 1])]
    #[TestWith([42, 2])]
    public function testTheMarkerUsesTheRemainingWidthAfterTheListNumber(int $width, int $offset): void
    {
        $css = 'ol{list-style:decimal inside;padding:0}li{font:15px Helvetica;overflow:hidden;white-space:nowrap;'
            .'width:'.$width.'px;text-overflow:"-"}';
        [[$line]] = $this->pages('<ol><li>ABCD</li></ol>', $css, self::SHEET);
        self::assertEqualsWithDelta(26.68, $line->leftPx, 0.000001);
        self::assertSame($offset, $line->ellipsis->offset);
        self::assertSame(4995, $line->ellipsis->width);
    }

    #[TestWith([48, 1])]
    #[TestWith([49, 2])]
    public function testTheMarkerIsMeasuredInThousandthsOfAPixel(int $width, int $offset): void
    {
        $css = self::LABEL.'p{font:20px Helvetica;width:'.$width.'px;text-overflow:"aa"}';
        [[$line]] = $this->pages('<p>ABCDEFGHIJK</p>', $css, self::SHEET);
        self::assertSame($offset, $line->ellipsis->offset);
        self::assertSame(22240, $line->ellipsis->width);
    }

    public function testTheMarkerIsExcludedFromCopiedTextAndLinks(): void
    {
        $css = self::SHEET.self::LABEL.'p{text-overflow:".."}';
        $pdf = Pdf::html('<style>'.$css.'</style><p><a href="#">BOX-123456</a></p>', internalLinks: true)->output();
        self::assertStringContainsString('/Contents <424f582d313233343536>', $pdf);
        self::assertStringContainsString("<424f582d> Tj\n3 Tr\n<313233343536> Tj", $pdf);
        self::assertStringContainsString("0 Tr\n/Span << /ActualText () >> BDC", $pdf);
        self::assertStringContainsString("43.50 91.50 Tm <2e2e> Tj\nEMC", $pdf);
    }

    public function testGeneratedBlocksCanInheritTheMarker(): void
    {
        $css = self::LABEL.'p{overflow:visible;text-overflow:".."}'
            .'p::before{display:block;content:"ABCDEFGHI";overflow:hidden;text-overflow:inherit}';
        [[$first, $last]] = $this->pages('<p>OK</p>', $css, self::SHEET);
        self::assertSame('..', $first->ellipsis->text);
        self::assertNull($last->ellipsis);
    }

    public function testFeatureQueriesRecognizeQuotedMarkers(): void
    {
        $css = self::LABEL.'@supports (text-overflow:".."){p{text-overflow:".."}}';
        [[$line]] = $this->pages(self::BODY, $css, self::SHEET);
        self::assertSame('..', $line->ellipsis->text);
    }

    #[TestWith(['"漢"'])]
    #[TestWith(['"a" "b"'])]
    #[TestWith(['"-" ellipsis'])]
    public function testUnsupportedStringsFail(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->pages(self::BODY, self::LABEL.'p{text-overflow:'.$value.'}', self::SHEET);
    }

    public function testTheLimitCountsCharactersAfterDecodingEscapes(): void
    {
        $css = self::LABEL.'p{text-overflow:"'.str_repeat('\2026 ', 256);
        [[$line]] = $this->pages(self::BODY, $css.'"}', self::SHEET);
        self::assertSame(str_repeat("\x85", 256), $line->ellipsis->text);
        $this->expectException(InvalidArgumentException::class);
        $this->pages(self::BODY, $css.'A"}', self::SHEET);
    }

    public function testAQuotedEllipsisMatchesTheKeyword(): void
    {
        $html = '<style>'.self::LABEL.'p{text-overflow:%s}</style>'.self::BODY;
        self::assertSame(Pdf::html(sprintf($html, 'ellipsis'))->output(), Pdf::html(sprintf($html, '"…"'))->output());
    }

    public function testOnlyOverflowingLinesHaveMarkers(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/overflow-string-print.html');
        self::assertIsString($html);
        [$page] = $this->pages($html, '', '');
        self::assertSame([null, null, 'X', '', null, '..', 'x y'], array_map(static fn ($line) => $line->ellipsis?->text, $page));
    }

    public function testAStringCanBeSetInAnInlineStyle(): void
    {
        [[$line]] = $this->pages('<p style="text-overflow:\'MiX\'">ABCDEFG</p>', self::LABEL, self::SHEET);
        self::assertSame('MiX', $line->ellipsis->text);
    }

    #[TestWith(['p{text-overflow:"..";text-overflow:var(--missing)}', null])]
    #[TestWith(['p{text-overflow:var(--missing,"end")}', 'end'])]
    #[TestWith(['@layer base{p{text-overflow:"+"}}p{text-overflow:revert-layer}', '+'])]
    #[TestWith(['p{text-overflow:"a"!important;text-overflow:"b"}', 'a'])]
    public function testTheMarkerFollowsTheCascade(string $rule, ?string $marker): void
    {
        [[$line]] = $this->pages(self::BODY, self::LABEL.$rule, self::SHEET);
        self::assertSame($marker, $line->ellipsis?->text);
    }
}
