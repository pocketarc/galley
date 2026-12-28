<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ContainedBodyBackgroundTest extends PaginationTestCase
{
    private const string PAGE = '@page {size:160px 100px;margin:10px;background:blue}';
    private const string BLUE = "0.000000 0.000000 1.000000 rg\n0.00 0.00 120.00 75.00 re f";
    private const string RED = "1.000000 0.000000 0.000000 rg\n";

    #[TestWith(['style'])]
    #[TestWith(['paint'])]
    #[TestWith(['layout'])]
    #[TestWith(['content'])]
    #[TestWith(['layout style'])]
    #[TestWith(['paint layout'])]
    #[TestWith(['style paint'])]
    #[TestWith(['paint style layout'])]
    public function testBodyBackgroundStaysInsideTheBodyBoxUnderContainment(string $contain): void
    {
        foreach (['html', 'body'] as $tag) {
            $rules = $tag.' {contain:'.$contain.'} body {background:red;width:80px}';
            $html = '<style>'.self::PAGE.$rules.'</style>Orders';
            self::assertNull(Flow::read($html, new Paper())->background);
            [$page] = $this->pages('Orders', $rules, self::PAGE);
            self::assertContainsEquals(new Rectangle('ff0000', 10, 10, 80, 20), $page);
        }
    }

    public function testPageBackgroundIsVisibleBelowAShortBody(): void
    {
        $html = '<style>'.self::PAGE.'html {contain:paint} body {background:currentColor;color:red}</style>A';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString(self::BLUE, $bytes);
        self::assertStringContainsString(self::RED.'7.50 52.50 105.00 15.00 re f', $bytes);
        self::assertSame(2, substr_count($bytes, ' re f'));
    }

    public function testBodyBackgroundClippingAppliesWhenPropagationStopsUnderContainment(): void
    {
        $css = 'body {contain:content;padding:4px 6px;background:red content-box}';
        [$page] = $this->pages('A', $css, self::PAGE);
        self::assertContainsEquals(new Rectangle('ff0000', 16, 14, 128, 20), $page);
        self::assertSame([['A', 16, 28]], $this->lines([$page])[0]);
    }

    #[TestWith(['p {contain:content}'])]
    #[TestWith(['html {contain:inherit} body {contain:inherit}'])]
    #[TestWith(['html {contain:initial} body {contain:unset}'])]
    #[TestWith(['html,body {contain:none}'])]
    #[TestWith(['@media screen {html,body {contain:layout}}'])]
    public function testBackgroundPropagationStopsOnlyForContainmentOnTheRootOrBody(string $rule): void
    {
        $html = '<style>'.self::PAGE.$rule.'body {width:80px;background:red}</style><p>A</p>';
        self::assertSame('ff0000', Flow::read($html, new Paper())->background);
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString(self::RED.'7.50 7.50 105.00 60.00 re f', $bytes);
        self::assertSame(2, substr_count($bytes, ' re f'));
    }

    #[TestWith(['body {contain:paint;contain:none}', 'ff0000'])]
    #[TestWith(['html {contain:none!important;contain:style}', 'ff0000'])]
    #[TestWith(['html {--scope:style} body {contain:var(--scope)}', null])]
    #[TestWith(['body {contain:layout!important;contain:none}', null])]
    #[TestWith(['body {contain:paint;contain:var(--missing)}', 'ff0000'])]
    #[TestWith(['@layer base {body {contain:paint}} body {contain:revert-layer}', null])]
    public function testBodyBackgroundDependsOnlyOnTheWinningContainmentValue(string $rule, ?string $color): void
    {
        $html = '<style>'.$rule.'body {background:red}</style>A';
        self::assertSame($color, Flow::read($html, new Paper())->background);
    }

    public function testContainedBodyWithZeroHeightHasNoVisibleBackground(): void
    {
        $html = '<style>'.self::PAGE.'body {contain:style;background:red}</style><body></body>';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString(self::BLUE, $bytes);
        self::assertSame(1, substr_count($bytes, ' re f'));
    }

    public function testPageBackgroundIsVisibleOnBlankSheets(): void
    {
        $html = '<style>'.self::PAGE.'body {contain:layout;background:red} p {break-before:right}</style>A<p>B</p>';
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertStringContainsString(self::RED, $streams[1][0]);
        self::assertSame("/Artifact BMC\nq\n".self::BLUE."\nQ\nEMC\n", $streams[1][1]);
        self::assertStringContainsString(self::RED, $streams[1][2]);
    }

    public function testBodyBackgroundIsPaintedOnEachFragment(): void
    {
        $css = 'body {contain:content;background:red content-box;padding:0 4px 8px}';
        $pages = $this->pages('A<br>B<br>C', $css);
        self::assertCount(2, $pages);
        self::assertContainsEquals(new Rectangle('ff0000', 12, 4, 88, 40), $pages[0]);
        self::assertContainsEquals(new Rectangle('ff0000', 8, 8, 88, 20), $pages[1]);
    }

    public function testBodyCanInheritContainmentFromTheRoot(): void
    {
        $html = '<style>'.self::PAGE.'html {contain:style} body {contain:inherit;background:red}</style>A';
        self::assertStringContainsString(self::RED.'7.50 52.50 105.00 15.00 re f', Pdf::html($html)->output());
    }

    public function testBodyBackgroundAccountsForMarginsAndPaddingUnderContainment(): void
    {
        $css = 'body {contain:layout;margin:6px 12px;padding:4px;background:red}';
        [$page] = $this->pages('Orders', $css, self::PAGE);
        self::assertContainsEquals(new Rectangle('ff0000', 22, 16, 116, 28), $page);
        self::assertSame([['Orders', 26, 34]], $this->lines([$page])[0]);
    }

    #[TestWith(['html'])]
    #[TestWith(['body'])]
    public function testBodyBackgroundPropagatesOnlyWhenTheBodyIsVisible(string $tag): void
    {
        $html = '<style>'.self::PAGE.$tag.' {display:none} body {contain:paint;background:red}</style>A';
        $expected = $tag === 'html' ? Pdf::html('', new Paper(160, 100, 10)) : Pdf::html('<style>'.self::PAGE.'</style>');
        self::assertSame($expected->output(), Pdf::html($html)->output());
    }

    #[TestWith(['background:red'])]
    #[TestWith(['background:transparent'])]
    #[TestWith(['background:currentColor;color:red'])]
    #[TestWith(['background:red padding-box;border:2px solid navy'])]
    public function testBodyBackgroundMatchesThatOfAnEquivalentContainedBlock(string $background): void
    {
        $style = ' {contain:paint;padding:4px;width:100px;'.$background.'}';
        $expected = '<style>'.self::PAGE.'section'.$style.'</style><section>Orders</section>';
        $actual = '<style>'.self::PAGE.'body'.$style.'</style>Orders';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($actual)->output());
    }

    #[TestWith(['revert'])]
    #[TestWith(['revert-layer'])]
    public function testBodyBackgroundPropagationResumesAfterRollback(string $rollback): void
    {
        $html = '<style>body {contain:layout;contain:'.$rollback.';background:red}</style>A';
        self::assertSame('ff0000', Flow::read($html, new Paper())->background);
    }

    public function testBodyBackgroundRemainsTranslucentUnderContainment(): void
    {
        $html = '<style>'.self::PAGE.'body {contain:paint;background:#ff000080}</style>A';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/ca 0.501961', $bytes);
        self::assertStringContainsString(self::RED.'7.50 52.50 105.00 15.00 re f', $bytes);
        self::assertSame(2, substr_count($bytes, ' re f'));
    }

    public function testBodyBackgroundMatchesTheRootAndBodyBoxBoundaries(): void
    {
        $css = 'html {contain:paint;padding:4px;width:100px} body {height:32px;background:red}';
        [$page] = $this->pages('A', $css, self::PAGE);
        self::assertContainsEquals(new Rectangle('ff0000', 14, 14, 100, 32), $page);
    }

    public function testContainedBodyAndChildCanShareABackground(): void
    {
        $css = 'html {contain:layout} body {padding:4px} body,p {background:red}';
        [$page] = $this->pages('<p>A</p>', $css, self::PAGE);
        self::assertEquals(new Rectangle('ff0000', 10, 10, 140, 28), $page[0]);
        self::assertEquals(new Rectangle('ff0000', 14, 14, 132, 20), $page[1]);
    }

    public function testBodyBackgroundExcludesPagePaddingUnderBodyContainment(): void
    {
        $css = 'body {contain:style;background:red} @page {padding:6px 12px}';
        [$page] = $this->pages('A', $css, self::PAGE);
        self::assertContainsEquals(new Rectangle('ff0000', 22, 16, 116, 20), $page);
    }
}
