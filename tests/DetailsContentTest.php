<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class DetailsContentTest extends PaginationTestCase
{
    public function testContentBoxesMatchTheReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/details-content-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[
            ['Orders', 26, 24], ['Fees', 22, 48], ['Returns', 26, 72], ['Total', 10, 100],
        ]], $this->lines($pages));
        self::assertSame([ListSymbol::DisclosureClosed, ListSymbol::DisclosureOpen], array_column($pages[0], 'symbol'));
    }

    public function testPrintRulesRevealContentWithoutChangingOpenState(): void
    {
        $css = '@media print{@supports selector(::details-content) and (content-visibility:visible){'
            .'details::details-content{content-visibility:visible}}}'
            .'details:open>summary::before{content:"+"}details:not([open])>summary::before{content:"-"}';
        $body = '<details open name=x><summary>A</summary>1</details>'
            .'<details open name=x><summary>B</summary>2</details><details>3</details>';
        $this->assertPdfPages($css, $body, ['+A1-B2Details3']);
        $this->assertPdfPages('@media screen{::details-content{content-visibility:visible}}', $body, ['A1BDetails']);
    }

    #[TestWith(['', ''])]
    #[TestWith([' open', 'content-visibility:hidden'])]
    public function testHiddenContentPreservesBordersAndPadding(string $state, string $rule): void
    {
        $body = '<details'.$state.'><summary>A</summary>Hidden</details><p>B</p>';
        $pages = $this->pages($body, '::details-content{padding:3px;border:2px solid green;'.$rule.'}', '');
        self::assertSame([[['A', 64, 62], ['B', 48, 92]]], $this->lines($pages));
        $borders = array_filter($pages[0], static fn ($item) => $item instanceof Rectangle);
        self::assertSame(array_fill(0, 4, '008000'), array_column($borders, 'color'));
    }

    public function testDisplayNoneRemovesTheWholeContentBox(): void
    {
        $css = 'details::details-content{display:var(--box,none);padding:3px;border:2px solid;content-visibility:visible}';
        $body = '<details open><summary>A</summary>Hidden</details><p>B</p>';
        $pages = $this->pages($body, $css, '');
        self::assertSame([[['A', 64, 62], ['B', 48, 82]]], $this->lines($pages));
        self::assertCount(3, $pages[0]);
    }

    public function testContentStylesSkipTheFirstSummary(): void
    {
        $css = 'details::details-content{color:navy;content-visibility:visible}';
        $body = '<details>Fees<summary>Orders</summary><summary>Returns</summary></details>';
        $page = $this->pages($body, $css, '')[0];
        self::assertSame(['Orders', 'Fees', 'Returns'], array_column($page, 'text'));
        self::assertSame(['000000', '000080', '000080'], array_column($page, 'color'));
    }

    public function testNestedBoxesInheritVariablesFromTheirOwnParents(): void
    {
        $css = 'body{--ink:navy;--state:visible}details::details-content{--ink:red;content-visibility:var(--state)}'
            .'details details::details-content{--ink:green}summary,p{color:var(--ink)}';
        $body = '<details><summary>One</summary><p>A</p><details><summary>Two</summary><p>B</p></details>'
            .'<p>C</p></details><p>D</p>';
        $page = $this->pages($body, $css, '')[0];
        self::assertSame(['One', 'A', 'Two', 'B', 'C', 'D'], array_column($page, 'text'));
        self::assertSame(['000080', 'ff0000', 'ff0000', '008000', 'ff0000', '000080'], array_column($page, 'color'));
    }

    #[TestWith(['details::DETAILS-CONTENT{content-visibility:VISIBLE}::details-content{content-visibility:hidden}', 'AB'])]
    #[TestWith(['::details-content{content-visibility:visible!important}#a::details-content{content-visibility:hidden}', 'AB'])]
    #[TestWith(['::details-content{content-visibility:visible;content-visibility:revert}', 'A'])]
    #[TestWith(['::details-content{content-visibility:initial}', 'AB'])]
    #[TestWith(['::details-content{content-visibility:unset}', 'AB'])]
    #[TestWith(['details::d\65 tails-content{content-visibility:var(--missing,visible)}', 'AB'])]
    #[TestWith(['@layer a{::details-content{content-visibility:visible}}'
        .'@layer b{::details-content{content-visibility:hidden;content-visibility:revert-layer}}', 'AB'])]
    public function testContentRulesFollowTheCascade(string $css, string $expected): void
    {
        $this->assertPdfPages($css, '<details id=a><summary>A</summary>B</details>', [$expected]);
    }

    public function testOnlyDisclosuresHaveContentBoxes(): void
    {
        $css = 'p::details-content{display:none}div{display:none}::details-content{content-visibility:visible}';
        $this->assertPdfPages($css, '<p>A</p><details>B</details><div>Hidden</div>', ['ADetailsB']);
    }

    #[TestWith(['display:none'])]
    #[TestWith(['content-visibility:hidden'])]
    public function testCrossReferencesAndLinksUsePrintedContents(string $hidden): void
    {
        $style = '<style>details::details-content{content-visibility:visible}details:open::details-content{'.$hidden.'}'
            .'h1{bookmark-label:target-text("#orders") "/" target-text("#fees") "/" target-text("#total")}</style>';
        $body = '<h1>Index</h1><a href="#fees">A</a><a href="#total">B</a>'
            .'<details id=orders><summary>Orders</summary><p id=fees>Fees</p></details>'
            .'<details open><summary>Returns</summary><p id=total>Total</p></details>';
        $pdf = Pdf::html($style.$body, internalLinks: true)->output();
        self::assertStringContainsString('/Title <'.bin2hex('Orders Fees/Fees/').'> /Parent', $pdf);
        self::assertSame(1, substr_count($pdf, '/Subtype /Link'));
        self::assertStringContainsString('/Contents <41>', $pdf);
    }

    public function testOnlyPrintedContentsChangeCountersAndRunningTitles(): void
    {
        $css = 'body{counter-reset:n}p{counter-increment:n}details{string-set:part content()}'
            .'@page{@top-left{content:string(part)}}nav::after{content:counter(n)}'
            .'::details-content{content-visibility:visible}details:open::details-content{content-visibility:hidden}';
        $body = '<details><summary>Orders</summary><p>Fees</p></details>'
            .'<details open><summary>Returns</summary><p>Hidden</p></details><nav></nav>';
        $this->assertPdfPages($css, $body, ['OrdersFeesReturns1Orders Fees']);
    }

    public function testContentBreaksAndBookmarksFollowVisibility(): void
    {
        $style = '<style>details::details-content{content-visibility:visible;break-before:page}'
            .'details:open::details-content{display:none}</style>';
        $body = '<details><summary>Orders</summary><h2>Fees</h2></details>'
            .'<details open><summary>Returns</summary><h2>Hidden</h2></details>';
        $pdf = Pdf::html($style.$body)->output();
        self::assertSame(2, substr_count($pdf, '/Type /Page '));
        self::assertSame(1, substr_count($pdf, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('Fees').'> /Parent', $pdf);
    }

    public function testTheContentBoxSeparatesTextFromGeneratedSuffixes(): void
    {
        $pages = $this->pages('<details open><summary>A</summary>B</details>', 'details::after{content:"!"}', '');
        self::assertSame([[['A', 64, 62], ['B', 48, 82], ['!', 48, 102]]], $this->lines($pages));
    }

    #[TestWith(['details:details-content{color:navy}'])]
    #[TestWith(['details::details-content::before{content:"A"}'])]
    #[TestWith(['details::details-content{content:"A"}', '::details-content'])]
    #[TestWith(['details::details-content{content-visibility:invalid}'])]
    #[TestWith(['details::details-content{display:var(--type,inline)}', '::details-content'])]
    #[TestWith(['details::before{content-visibility:hidden}'])]
    public function testUnsupportedContentRulesAreRejected(string $css, ?string $context = null): void
    {
        $this->expectException(InvalidArgumentException::class);
        if ($context !== null) {
            $this->expectExceptionMessage($context);
        }
        Pdf::html('<style>'.$css.'</style><details>Fees</details>');
    }

    public function testContentBoxesPreserveSourceOrderAcrossLayoutPasses(): void
    {
        $css = 'details::details-content{content-visibility:visible}p:first-child+summary::before{content:"+"}'
            .'nav::before{content:target-counter("#x",page) "/" target-text("#x")}p{break-before:page}';
        $body = '<nav></nav><details><p id=x>Fees</p><summary id=x>Orders</summary></details>';
        $this->assertPdfPages($css, $body, ['2/Fees+Orders', 'Fees']);
    }

    public function testContentBoxBackgroundFollowsInheritance(): void
    {
        $css = 'details::details-content{background:navy}p{background:inherit}';
        $body = '<details open><summary>Orders</summary><p>Fees</p></details>';
        $page = $this->pages($body, $css, '')[0];
        $boxes = array_filter($page, static fn ($item) => $item instanceof Rectangle);
        self::assertSame(['000080', '000080'], array_column($boxes, 'color'));
    }
}
