<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class BookmarkVariablesTest extends TestCase
{
    private function compare(string $css, string $reference, string $body = '<p>X</p>'): void
    {
        $pdf = static fn (string $style) => Pdf::html('<style>'.$style.'</style>'.$body)->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    public function testRunningHeadersAndBookmarksShareTheSameVariable(): void
    {
        $base = __DIR__.'/../proof/fixtures/bookmark-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html)->output();
        self::assertSame(Pdf::html($reference)->output(), $pdf);
        self::assertSame(2, preg_match_all('~^(\d+) 0 obj\n<< /Type /Page ~m', $pdf, $pages));
        foreach (['Stock / 1 of 2', 'Returns / 2 of 2'] as $index => $label) {
            self::assertMatchesRegularExpression('~/Title <'.bin2hex($label).'> .* /Dest \['.$pages[1][$index].' 0 R ~', $pdf);
        }
        foreach (['1. Stock', '2. Returns'] as $title) {
            self::assertStringContainsString('<'.bin2hex($title).'> Tj', $pdf);
        }
    }

    public function testBookmarkVariablesReadCountersWithoutPageMargins(): void
    {
        $this->compare('body{counter-reset:n 5}h2{counter-increment:n;--l:counter(n) " " counter(page) "/" counter(pages);'
            .'bookmark-label:var(--l)}h2+h2{break-before:page}',
            'h2{bookmark-label:"6 1/2"}h2+h2{break-before:page;bookmark-label:"7 2/2"}', '<h2>A</h2><h2>B</h2>');
    }

    public function testBookmarkVariablesSetLevelsAndCollapseChildren(): void
    {
        $body = '<h1>A</h1><p>B</p>';
        $css = 'p{--l:calc(1 + 1);bookmark-level:var(--l)}h1{--s:closed;bookmark-state:var(--s)}';
        $this->compare($css, 'p{bookmark-level:2}h1{bookmark-state:closed}', $body);
        self::assertMatchesRegularExpression('~/Title <41> .* /Count -1 ~', Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    public function testVariablesCarrySeveralRunningTitles(): void
    {
        $this->compare('h2{--a:Title attr(data-title,content());--b:Short attr(title);string-set:var(--a),var(--b)}'
            .'@page{@top-left{content:string(Title) "/" string(Short)}}',
            '@page{@top-left{content:"Orders/A"}}', '<h2 title=A>Orders</h2>');
    }

    public function testVariableLabelsReadGeneratedTextAndCrossReferences(): void
    {
        $this->compare('h2{--label:content(before) " " target-text("#t") " " target-counter("#t",page);bookmark-label:var(--label)}'
            .'h2::before{content:"See"}p{break-before:page}', 'h2::before{content:"See"}h2{bookmark-label:"See Part 2"}p{break-before:page}',
            '<h2>Index</h2><p id=t>Part</p>');
    }

    public function testMissingVariablesRestoreInitialBookmarkValues(): void
    {
        foreach (['initial', 'UNSET', 'var(--absent)'] as $value) {
            $this->compare("h2{bookmark-level:2;bookmark-level:{$value}}", 'h2{bookmark-level:none}', '<h2>A</h2>');
            $this->compare('h2{bookmark-label:"Y";bookmark-label:'.$value.'}h2::before{content:"U"}',
                'h2::before{content:"U"}', '<h2>X</h2>');
            $this->compare("h1{bookmark-state:closed;bookmark-state:{$value}}", '', '<h1>A</h1><h2>B</h2>');
            $this->compare('p{string-set:t "Y";string-set:'.$value.'}@page{@top-left{content:string(t)}}',
                'p{string-set:none}@page{@top-left{content:string(t)}}');
        }
        $this->compare('h2{--x:var(--x);bookmark-level:var(--x)}', 'h2{bookmark-level:none}', '<h2>A</h2>');
    }

    public function testVariablesInMetadataAndHiddenRunningTitles(): void
    {
        $this->compare('title{--t:Doc content();string-set:var(--t)}p{display:none;--l:Section content();string-set:var(--l)}'
            .'@page{@top-left{content:string(Doc) "/" string(Section)}}', 'p{display:none}@page{@top-left{content:"Book/Part"}}',
            '<title>Book</title><p>Part</p><div>A</div>');
    }

    #[TestWith(['p{--s:none;bookmark-label:var(--s)}'])]
    #[TestWith(['p{--s:0;bookmark-level:var(--s)}'])]
    #[TestWith(['p{--s:close;bookmark-state:var(--s)}'])]
    #[TestWith(['p{--s:t content(marker);string-set:var(--s)}'])]
    #[TestWith(['p{--s:none "X";string-set:var(--s)}'])]
    #[TestWith(['p{--s:"明" invalid;bookmark-label:var(--s)}'])]
    #[TestWith(['p{--s:"明";string-set:t var(--s)}'])]
    #[TestWith(['p::before{--s:t content();string-set:var(--s);content:"A"}'])]
    #[TestWith(['span{--s:closed;bookmark-state:var(--s)}'])]
    #[TestWith(['@page{--s:1;bookmark-level:var(--s)}'])]
    #[TestWith(['@page{@top-left{--s:"X";bookmark-label:var(--s)}}'])]
    public function testInvalidBookmarkAndTitleVariablesFailAfterSubstitution(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>X</span></p>');
    }

    public function testVariableLabelsPreserveCounterStyleNames(): void
    {
        $this->compare(':root{--l:content() " " counter(page,Step)}h2{bookmark-label:var(--l)}'
            .'@counter-style Step{system:extends decimal;pad:2 "0"}', 'h2{bookmark-label:"Orders 01"}', '<h2>Orders</h2>');
    }

    public function testBookmarkVariablesFollowTheCascade(): void
    {
        $this->compare('p{--s:"明";bookmark-level:1;bookmark-label:var(--s)}',
            'p{bookmark-level:1;bookmark-label:"明"}');
        $this->compare('h2{--head:"A";bookmark-label:var(--head)!important;bookmark-label:"B"}',
            'h2{bookmark-label:"A"}', '<h2>Title</h2>');
        $this->compare('h2{--bad:invalid;bookmark-label:var(--bad);bookmark-label:var(--missing,content())}',
            '', '<h2>Title</h2>');
    }
}
