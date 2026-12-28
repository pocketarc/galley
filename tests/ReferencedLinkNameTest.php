<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class ReferencedLinkNameTest extends TestCase
{
    private static function assertName(string $html, string $bytes, int $links = 1): void
    {
        $pdf = Pdf::html($html, internalLinks: true)->output();
        self::assertSame(1, preg_match_all('~(\d+) 0 obj\n<'.bin2hex($bytes).'>\nendobj~', $pdf, $matches));
        $ref = $matches[1][0].' 0 R';
        self::assertSame($links, substr_count($pdf, '/Alt '.$ref));
        self::assertSame($links, substr_count($pdf, '/Contents '.$ref.' /StructParent '));
    }

    public function testReferencedTextTakesPrecedenceOverTheExplicitLabel(): void
    {
        $html = '<p id=a>  A&#9;&amp; B </p><p id=b>0</p>'
            .'<a href="#" aria-labelledby=" b&#10;a&#12;b missing " aria-label="Other">Details</a>'
            .'<a href="#a" aria-labelledby="b a b missing">See</a>';
        self::assertName($html, '0 A & B', 2);
    }

    public function testTheLinkCanCombineItsOwnTextWithAHeading(): void
    {
        self::assertName('<a id="more" href="#fees" aria-labelledby="more fees">Read more</a>'
            .'<h2 id="fees">About fees</h2>', 'Read more About fees');
        self::assertName('<a id=x href="#" aria-label="Open" aria-labelledby="x title">Link</a>'
            .'<span id=title>Report</span>', 'Open Report');
    }

    #[TestWith([''])]
    #[TestWith([' &#9; &#13; '])]
    #[TestWith(['missing'])]
    #[TestWith(['empty missing css'])]
    public function testMissingOrEmptyReferencesFallBackToTheExplicitLabel(string $ids): void
    {
        $html = '<style id=css>p {color:red}</style><p id=empty> </p><a href="#" aria-labelledby="'.$ids.'">View</a>';
        self::assertName(str_replace('href=', 'aria-label=" Open " href=', $html), 'Open');
        self::assertSame(Pdf::html(str_replace(' aria-labelledby="'.$ids.'"', '', $html), internalLinks: true)->output(),
            Pdf::html($html, internalLinks: true)->output());
    }

    public function testOnlyIdsNameLinksAndTheFirstMatchingIdWins(): void
    {
        self::assertName('<a href="#" aria-labelledby="named abc %41 right 0">View</a><a name=named>Name</a>'
            .'<p id=Abc>Mixed case</p><p id=A>Decoded</p><p id=right>First</p><p id=right>Second</p>'
            .'<span id="0" title="Title"></span>', 'First Title');
    }

    #[TestWith(['<p id=l hidden>First <span hidden>second</span></p>'])]
    #[TestWith(['<div hidden><p id=l>First <span hidden>second</span></p></div>'])]
    #[TestWith(['<p id=l style="display:none">First <span hidden>second</span></p>'])]
    public function testDirectlyReferencedHiddenLabelsIncludeTheirDescendants(string $label): void
    {
        self::assertName('<a href="#" aria-labelledby="l">Info</a>'.$label, 'First second');
    }

    public function testVisibleLabelsSkipHiddenContent(): void
    {
        self::assertName('<a href="#" aria-labelledby="l">Info</a><p id=l>F<span hidden>hidden</span>i'
            .'<span style="display:none">absent</span>r&shy;st <span hidden style="display:inline">second</span></p>',
            'First second');
    }

    public function testReferencesDoNotChainOrRecurse(): void
    {
        self::assertName('<a href="#" aria-labelledby="l part">Info</a><p id=l><a id=part aria-labelledby="other">A</a>'
            .'<a aria-label="B">Ignored</a></p><span id=other>Other</span>', 'AB');
        self::assertName('<a id=x href="#" aria-labelledby="y">X</a><a id=y aria-labelledby="x">Y</a>', 'Y');
    }

    #[TestWith(['', '1. [AB CD E F]'])]
    #[TestWith(['li::marker {content:"USD "}', 'USD [AB CD E F]'])]
    #[TestWith(['li::marker {content:"€ "}', '€ [AB CD E F]'])]
    public function testGeneratedTextAndBlockBoundariesContributeToTheName(string $css, string $expected): void
    {
        $html = '<style>li::before{content:"["}li::after{content:"]"}'.$css.'</style>'
            .'<a href="#" aria-labelledby="l">Info</a><ol><li id=l>A<span>B</span><br>C&#x200b;D<p>E</p>F</li></ol>';
        self::assertName($html, str_contains($expected, '€') ? "\xfe\xff".mb_convert_encoding($expected, 'UTF-16BE', 'UTF-8') : $expected);
    }

    #[TestWith(['#', false])]
    #[TestWith(['#missing', true])]
    #[TestWith(['https://example.org/', true])]
    public function testInactiveLinksDoNotReadReferencedText(string $href, bool $enabled): void
    {
        $html = '<a href="'.$href.'" aria-labelledby="l">Info</a><p id=l hidden>'.str_repeat('A', 65536).'</p>';
        $pdf = Pdf::html($html, internalLinks: $enabled)->output();
        self::assertStringNotContainsString('/Alt ', $pdf);
        self::assertStringNotContainsString('/Annots ', $pdf);
    }

    public function testTheCombinedNameHasOnePdfStringLimit(): void
    {
        $html = '<a href="#" aria-labelledby="a b">See</a><span hidden id=a>'.str_repeat('A', 65533).'</span>';
        self::assertStringContainsString('/Alt ', Pdf::html($html.'<span id=b>B</span>', internalLinks: true)->output());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Alt');
        Pdf::html($html.'<span id=b>BC</span>', internalLinks: true);
    }

    public function testTheReferencedTextCanUseUnicodeOutsideThePageFont(): void
    {
        self::assertName('<a href="#" aria-labelledby="l">See</a><span hidden id=l>注文&#x1f331;</span>',
            "\xfe\xff\x6c\xe8\x65\x87\xd8\x3c\xdf\x31");
    }
}
