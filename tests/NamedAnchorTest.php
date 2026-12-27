<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class NamedAnchorTest extends PaginationTestCase
{
    public function testTheContentsPageUsesNamedAnchors(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/named-anchors-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/named-anchors-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(3, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['#fees', '<a name=fees>First</a><p id=fees>Second</p>', 'Second'])]
    #[TestWith(['#fees', '<a name=fees>First</a><a name=fees>Second</a>', 'First'])]
    #[TestWith(['#fees', '<a name=Fees>First</a><a name=fees>Second</a>', 'Second'])]
    #[TestWith(['#fees', '<a name=Fees>First</a>', ''])]
    #[TestWith(['#%66ees', '<p id=fees>First</p><a name="%66ees">Second</a>', 'Second'])]
    #[TestWith(['#%66ees', '<a name="%66ees">First</a><p id="%66ees">Second</p>', 'Second'])]
    #[TestWith(['#%66ees', '<a name=fees>First</a><p id=fees>Second</p>', 'Second'])]
    #[TestWith(['#%66ees', '<a name=fees>First</a>', 'First'])]
    #[TestWith(['#a%20b', '<a name="a b">Fees</a>', 'Fees'])]
    #[TestWith(['#a b', '<a name="a b">First</a><a name="a%20b">Second</a>', 'Second'])]
    #[TestWith(['#a+b', '<a name="a b">First</a><a name="a+b">Second</a>', 'Second'])]
    #[TestWith(['#A%26B', '<a name="A&amp;B">Notes</a>', 'Notes'])]
    #[TestWith(['#0', '<a name="0">Notes</a>', 'Notes'])]
    #[TestWith(['#fees%00', '<p id=fees>First</p><a name=fees>Second</a>', ''])]
    #[TestWith(['#', '<a name="">Notes</a>', ''])]
    #[TestWith(['other.html#fees', '<a name=fees>Fees</a>', ''])]
    public function testFragmentLookupFollowsHtmlTreeOrder(string $href, string $body, string $expected): void
    {
        $rules = '<style>nav a::after{content:"[" target-text(attr(href)) "]"}</style>';
        $before = '<nav><a href="'.$href.'">See';
        $after = '</a></nav>'.$body;
        self::assertSame(Pdf::html($before.'['.$expected.']'.$after)->output(),
            Pdf::html($rules.$before.$after)->output());
    }

    public function testNamesDoNotCreateLinks(): void
    {
        $rules = '<style>a:link{color:red}a[name]::after{content:" " attr(name)}</style>';
        self::assertSame(Pdf::html('<p>See Fees</p>')->output(), Pdf::html($rules.'<p><a name=Fees>See</a></p>')->output());
    }

    #[TestWith(['<a name=terms>Terms</a>', '<a name=fees>Fees</a>'])]
    #[TestWith(['<a id=terms>Terms</a>', '<a id=terms name=fees>Fees</a>'])]
    #[TestWith(['<a id=terms name=fees>Fees</a>', '<a id=terms>Terms</a>', 'F Fees 2 / F Fees 2', 'Fees', 'Terms'])]
    public function testTwoNamesKeepTheirOwnTextInitialsAndPages(
        string $first, string $second, string $expected = 'T Terms 2 / F Fees 3',
        string $firstText = 'Terms', string $secondText = 'Fees',
    ): void {
        $rules = 'p{break-before:page}nav::after{content:target-text("#terms",first-letter) " " target-text("#terms")'
            .' " " target-counter("#terms",page) " / " target-text("#fees",first-letter) " " target-text("#fees")'
            .' " " target-counter("#fees",page)}';
        $this->assertPdfPages($rules, '<nav></nav><p>'.$first.'</p><p>'.$second.'</p>', [$expected, $firstText, $secondText]);
    }

    public function testAnchorsWithDuplicateIdsKeepSeparateCountersAndLabels(): void
    {
        $rules = 'body{counter-reset:Part}a{counter-increment:Part}a::before{content:counter(Part) ". "}'
            .'nav::before{content:target-text("#x",before) target-counter("#x",Part) " / "'
            .'target-text("#y",before) target-counter("#y",Part)}';
        $this->assertPdfPages($rules, '<nav></nav><a id=x>A</a><a id=x name=y>B</a>', ['1.1 / 2.21. A2. B']);
    }

    public function testTheSameAnchorCanHaveAnIdAndAName(): void
    {
        $rules = 'nav::after{content:target-text("#fees") " / " target-text("#rates") " / "'
            .'target-counter("#fees",page) " / " target-counter("#rates",page)}';
        $this->assertPdfPages($rules, '<nav></nav><a id=fees name=rates>Fees</a>', ['Fees / Fees / 1 / 1Fees']);
    }

    #[TestWith(['<p hidden id=fees>First</p><a name=fees>Second</a>'])]
    #[TestWith(['<a hidden name=fees>First</a><a name=fees>Second</a>'])]
    public function testHiddenMatchesDoNotFallThroughToAnotherAnchor(string $html): void
    {
        $rules = 'nav::after{content:"[" target-text("#fees") target-counter("#fees",page) "]"}';
        $this->assertPdfPages($rules, '<nav></nav>'.$html, ['[]Second']);
    }

    public function testOnlyAnchorsAcceptTheNameAttributeInBodyText(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<span name=fees>Fees</span>');
    }

    public function testNamedAnchorsWorkInBookmarksAndRunningTitles(): void
    {
        $page = '@page{margin:40px;@top-center{content:string(Title)}}';
        $rules = 'h1{bookmark-label:target-text("#fees");string-set:Title target-text("#fees") " / " target-counter("#fees",page)}';
        $fixed = 'h1{bookmark-label:"Fees";string-set:Title "Fees / 1"}';
        $body = '<h1>Index</h1><a name=fees>Fees</a>';
        self::assertSame(Pdf::html('<style>'.$page.$fixed.'</style>'.$body)->output(),
            Pdf::html('<style>'.$page.$rules.'</style>'.$body)->output());
    }
}
