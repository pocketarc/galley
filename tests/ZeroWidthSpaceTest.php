<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ZeroWidthSpaceTest extends PaginationTestCase
{
    public function testTheCodeCanWrapAcrossSheetsWithoutAddingSpacesToTheBookmark(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/zero-width-space-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['ORD-', 0, 18]], [['57A9', 0, 18], ['ABCD', 24, 43], ['E F', 36, 68]]], $this->lines($pages));
        self::assertFalse($pages[0][0]->spaceAfter);
        self::assertFalse($pages[1][1]->spaceAfter);
        self::assertSame('ord-', $pages[0][0]->original);
        self::assertSame('57a9', $pages[1][0]->original);
        self::assertEquals(['background' => [new Rectangle('ffff00', 0, 3, 36, 20)]], $pages[1][0]->decorations());
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'H2', 'P'], $this->structure($bytes, [1, 2]));
        self::assertStringContainsString('/Title <'.bin2hex('ord-57a9').'>', $bytes);
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $text);
        self::assertSame('ORD-57A9ABCDE F', hex2bin(implode('', $text[1])));
    }

    #[TestWith(['&ZeroWidthSpace;'])]
    #[TestWith(['&#8203;'])]
    #[TestWith(['&#x200B;'])]
    #[TestWith(["\u{200b}"])]
    #[TestWith(['&#8203;&#8203;'])]
    #[TestWith(['<span>&#8203;</span>'])]
    public function testTheMarkerFitsWhereTheNextGlyphDoesNot(string $marker): void
    {
        $html = 'AB'.$marker.'CDEF';
        $pages = $this->pages($html, 'body {font-size:20px;overflow-wrap:normal}', '@page {size:48px 50px;margin:0}');
        self::assertSame([[['AB', 0, 18], ['CDEF', 0, 43]]], $this->lines($pages));
    }

    #[TestWith(['&#8203;&#8203;', ''])]
    #[TestWith(['A&#8203;&#8203;B&#8203;', 'AB'])]
    #[TestWith(['A &#8203; B', 'A B'])]
    #[TestWith(['A&#8203;&nbsp;B', 'A&nbsp;B'])]
    #[TestWith(['<h1>&#8203;</h1><p>X</p>', '<p>X</p>'])]
    #[TestWith(['<p lang="nl" style="text-transform:capitalize">i&#8203;js</p>', '<p lang="nl" style="text-transform:capitalize">ijs</p>'])]
    #[TestWith(['<u>A&#8203;B</u><i>&#8203;C</i>', '<u>AB</u><i>C</i>'])]
    #[TestWith(["<pre>A&#8203;\tB\n&#8203;C</pre>", "<pre>A\tB\nC</pre>"])]
    public function testUnusedMarkersLeaveThePdfUnchanged(string $input, string $expected): void
    {
        $css = '<style>body {letter-spacing:1px;word-spacing:3px}</style>';
        foreach (Font::cases() as $font) {
            self::assertSame(Pdf::html($css.$expected, font: $font)->output(), Pdf::html($css.$input, font: $font)->output());
        }
    }

    #[TestWith(['&#8203;'])]
    #[TestWith([' &#8203; &#8203; '])]
    public function testMarkersBetweenATermAndItsDescriptionKeepOneListItem(string $markers): void
    {
        $html = '<dl><dt>Size</dt>'.$markers.'<dd>Large</dd></dl>';
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody', 'P']]]],
            $this->structure(Pdf::html($html)->output(), [2]));
    }

    public function testMarkersAreTextForSelectorsAndDoNotChooseANamedPage(): void
    {
        $css = '@page {size:100px 100px;margin:0} @page label {width:140px}'
            .'p {page:label} div:empty + p {color:red} p:has(> wbr) {color:blue} p > span:first-child {color:green}';
        $html = '<style>'.$css.'</style><div>&#8203;</div><p>AB&#8203;<span>CD</span></p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame('label', $flow->firstPageName);
        [[$line]] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame('ABCD', $line->text);
        self::assertSame('000000', $line->color);
        self::assertSame([2 => '008000'], $line->colorChanges);
    }

    public function testPreservedNewlinesAndOptionalBreaksCanShareATextNode(): void
    {
        $pages = $this->pages("AB&#8203;CDEF\nG&#8203;HIJK", 'body {font-size:20px;white-space:pre-line}',
            '@page {size:48px 100px;margin:0}');
        self::assertSame(['AB', 'CDEF', 'G', 'HIJK'], array_column($pages[0], 'text'));
        self::assertSame([false, true, false, false], array_column($pages[0], 'spaceAfter'));
    }

    #[TestWith(['<span style="white-space:nowrap">AB&#8203;CDEF</span>'])]
    #[TestWith(['<pre>AB&ZeroWidthSpace;CDEF</pre>'])]
    #[TestWith(['AB<span hidden>&#8203;</span>CDEF'])]
    #[TestWith(['A&#x200c;B'])]
    public function testWrappingAndCharacterRestrictionsStillApply(string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>body {font-size:20px;overflow-wrap:normal}</style>'.$body, new Paper(48, 50, 0));
    }
}
