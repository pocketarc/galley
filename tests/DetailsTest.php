<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Pdf;

final class DetailsTest extends PaginationTestCase
{
    public function testOpenAndClosedSectionsMatchTheReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/details-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[
            ['Orders', 26, 24], ['Returns', 26, 44], ['Keep the receipt.', 10, 64],
            ['Fees', 46, 84], ['Details', 26, 104], ['Total', 10, 124],
        ]], $this->lines($pages));
        self::assertSame([
            ListSymbol::DisclosureClosed, ListSymbol::DisclosureOpen,
            ListSymbol::DisclosureClosed, ListSymbol::DisclosureOpen,
        ], array_column($pages[0], 'symbol'));
    }

    #[TestWith(['', 'Orders'])]
    #[TestWith([' open', 'OrdersFeesTotal'])]
    #[TestWith([' OPEN=""', 'OrdersFeesTotal'])]
    #[TestWith([' open="false"', 'OrdersFeesTotal'])]
    public function testPresenceOfOpenControlsTheContents(string $attribute, string $expected): void
    {
        $body = '<details'.$attribute.'><summary>Orders</summary>Fees<p>Total</p></details>';
        $this->assertPdfPages('', $body, [$expected]);
    }

    public function testFirstSummaryPrintsFirstWithoutChangingSelectorOrder(): void
    {
        $css = 'p:first-child + summary::before{content:"1"}p:first-child::before{content:"2"}'
            .'nav::before{content:target-text("#x")}';
        $body = '<nav></nav><details open><p id=x>Fees</p><summary id=x>Orders</summary></details>';
        $this->assertPdfPages($css, $body, ['Fees1Orders2Fees']);
    }

    public function testDefaultSummaryDoesNotMatchAuthorSelectors(): void
    {
        $css = 'summary{display:none}summary::before{content:"X"}details:empty::after{content:"!"}';
        $this->assertPdfPages($css, '<details></details><details open>Fees</details>', ['Details!DetailsFees']);
    }

    public function testGroupsKeepOnlyTheFirstOpenMember(): void
    {
        $css = 'details[open] > summary::before{content:"+"}details:not(:open) > summary::before{content:"-"}';
        $body = '<details name=x><summary>A</summary>1</details>'
            .'<details name=x open><summary>B</summary>2</details>'
            .'<section><details name=x open><summary>C</summary>3</details></section>'
            .'<details name=X open><summary>D</summary>4</details>'
            .'<details name="" open><summary>E</summary>5</details>'
            .'<details name="" open><summary>F</summary>6</details>';
        $this->assertPdfPages($css, $body, ['-A+B2-C+D4+E5+F6']);
    }

    public function testOpenSelectorUsesTheElementState(): void
    {
        $css = 'section:has(> :open)::before{content:"!"}details:OPEN > summary::before{content:"+"}'
            .'.section > summary::before{content:"X"}details:not(:open) > summary::after{content:"-"}';
        $body = '<section><details class=section open><summary>A</summary>B</details></section>'
            .'<section><details><summary>C</summary>D</details></section>';
        $this->assertPdfPages($css, $body, ['!+ABC-']);
    }

    public function testNestedDisclosuresKeepIndependentStates(): void
    {
        $inner = '<details open><summary>B</summary>C</details><details><summary>D</summary>E</details>';
        $this->assertPdfPages('', '<details><summary>A</summary>'.$inner.'</details>', ['A']);
        $this->assertPdfPages('', '<details open><summary>A</summary>'.$inner.'</details>', ['ABCD']);
    }

    public function testClosedContentsCannotForcePageBreaksOrCreateBookmarks(): void
    {
        $style = '<style>h1 {display:block;break-before:page}</style>';
        $body = '<summary>Orders</summary><h1>Fees</h1></details>';
        $closed = Pdf::html($style.'<details>'.$body)->output();
        self::assertSame(1, substr_count($closed, '/Type /Page '));
        self::assertStringNotContainsString('/Outlines', $closed);
        $open = Pdf::html($style.'<details open>'.$body)->output();
        self::assertSame(2, substr_count($open, '/Type /Page '));
        self::assertStringContainsString('/Title <'.bin2hex('Fees').'> /Parent', $open);
    }

    public function testClosedContentsDoNotProvideDestinations(): void
    {
        $links = '<a href="#orders">A</a> <a href="#fees">B</a>';
        $body = '<summary id=orders>Orders</summary><div><p id=fees>Fees</p></div></details>';
        $closed = Pdf::html($links.'<details>'.$body, internalLinks: true)->output();
        self::assertSame(1, substr_count($closed, '/Subtype /Link'));
        self::assertStringContainsString('/Contents <41>', $closed);
        $open = Pdf::html($links.'<details open>'.$body, internalLinks: true)->output();
        self::assertSame(2, substr_count($open, '/Subtype /Link'));
    }

    public function testSummaryMarkersDoNotAdvanceTheOuterList(): void
    {
        $items = '<li>A<details><summary>S</summary>Hidden</details></li><li>B<details></details></li>';
        $this->assertPdfPages('', '<ol>'.$items.'</ol>', ['1.AS2.BDetails']);
        $this->assertPdfPages('', '<ol reversed>'.$items.'</ol>', ['2.AS1.BDetails']);
    }

    public function testAuthorStylesCanReplaceTheSummaryMarker(): void
    {
        $css = 'summary::marker{content:"+"}.plain{display:block}.last::marker{content:none}';
        $body = '<details><summary>A</summary></details><details><summary class=plain>B</summary></details>'
            .'<details><summary class=last>C</summary></details>';
        $this->assertPdfPages($css, $body, ['+ABC']);
        self::assertSame([], array_column($this->pages($body, $css, '')[0], 'symbol'));
    }

    #[TestWith(['', 'Orders'])]
    #[TestWith([' open', 'Orders Fees Total'])]
    public function testCrossReferencesUseVisibleTextInDisplayOrder(string $attribute, string $expected): void
    {
        $css = '<style>h1{bookmark-label:target-text("#orders")}summary::before{content:"+"}</style>';
        $body = '<h1>Index</h1><details id=orders'.$attribute.'>Fees<summary>Orders</summary><p>Total</p></details>';
        $pdf = Pdf::html($css.$body)->output();
        self::assertStringContainsString('/Title <'.bin2hex($expected).'> /Parent', $pdf);
    }

    public function testOnlyTheFirstDirectSummaryGetsADisclosureMarker(): void
    {
        $body = '<details open><div><summary>Nested</summary></div><summary>First</summary>'
            .'<summary>Second</summary></details><summary>Standalone</summary>';
        $pages = $this->pages($body, '', '');
        self::assertSame([ListSymbol::DisclosureOpen], array_column($pages[0], 'symbol'));
        self::assertSame([[
            ['First', 64, 62], ['Nested', 48, 82], ['Second', 48, 102], ['Standalone', 48, 122],
        ]], $this->lines($pages));
    }

    public function testClosedContentsStayOutOfRunningTitles(): void
    {
        $css = '<style>@page{@top-left{content:string(t)}}details{string-set:t "Top " content()}</style>';
        $pdf = Pdf::html($css.'<details>Hidden<summary>Orders</summary>Fees</details>')->output();
        self::assertStringContainsString('<'.bin2hex('Top Orders').'> Tj', $pdf);
    }

    #[TestWith(['<summary open>Orders</summary>'])]
    #[TestWith(['<summary name=x>Orders</summary>'])]
    #[TestWith(['<details ontoggle="x"></details>'])]
    #[TestWith(['<details><script></script></details>'])]
    public function testInvalidDisclosureMarkupIsRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testHiddenSummaryDoesNotRevealTheRestOfTheSection(): void
    {
        $body = '<details><summary hidden>A</summary><summary>B</summary>C</details><p>D</p>';
        $this->assertPdfPages('', $body, ['D']);
        $this->assertPdfPages('summary{display:list-item}', $body, ['AD']);
    }

    public function testClosedSectionsDoNotChangeCountersOrQuotes(): void
    {
        $css = 'body{counter-reset:n}p{counter-increment:n}p::before{content:counter(n) open-quote}'
            .'q,p{quotes:"[" "]" "(" ")"}';
        $body = '<details><summary>A</summary><p>Hidden</p></details><q>X</q><p>B</p>';
        $this->assertPdfPages($css, $body, ['A[X]1[B']);
    }

    public function testSummaryMarkersFollowGeneratedContentAndInheritance(): void
    {
        $css = 'details::before{content:"B"}details::after{content:"A"}details{color:navy;text-transform:uppercase}';
        $pages = $this->pages('<details>Hidden</details>', $css, '');
        self::assertSame([[['B', 48, 62], ['DETAILS', 64, 82], ['A', 48, 102]]], $this->lines($pages));
        self::assertSame('000080', $pages[0][1]->bounds->color);
    }
}
