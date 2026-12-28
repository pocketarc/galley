<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class GeneratedContainmentTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';
    private const string LABEL = 'display:block;content:attr(data-code);width:60px;white-space:nowrap;text-overflow:".."';
    private const string BODY = '<p data-code=ABCDEFGHIJ>Orders Fees</p>';

    public function testPaintContainmentClipsOnlyTheGeneratedBlock(): void
    {
        $css = 'p::before {'.self::LABEL.';contain:paint}';
        [[$label, $line]] = $this->pages(self::BODY, $css, self::SHEET);
        self::assertSame('ABCDEFGHIJ', $label->text);
        self::assertEquals(new Clip(10, 10, 70, 30), $label->clip);
        self::assertSame(4, $label->ellipsis->offset);
        self::assertSame('..', $label->ellipsis->text);
        self::assertNull($line->clip);
        self::assertSame('Orders Fees', $line->text);
    }

    #[TestWith(['inline-size', false])]
    #[TestWith(['style', false])]
    #[TestWith(['layout', false])]
    #[TestWith(['paint', true])]
    #[TestWith(['content', true])]
    #[TestWith(['layout style', false])]
    #[TestWith(['paint inline-size', true])]
    #[TestWith(['style paint layout', true])]
    #[TestWith(['inline-size layout paint style', true])]
    public function testGeneratedBlocksSupportCombinedContainmentValues(string $value, bool $clips): void
    {
        $css = 'p::after {content:"B";display:block;contain:'.$value.';width:80px}';
        [[$line, $suffix]] = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertNull($line->clip);
        self::assertSame('B', $suffix->text);
        self::assertEquals($clips ? new Clip(10, 30, 90, 50) : null, $suffix->clip);
    }

    public function testAnInlinePrefixDoesNotClipTheLine(): void
    {
        $css = 'p::before {content:"A";contain:content} p::after {content:"C";contain:paint}';
        [[$line]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertSame('ABC', $line->text);
        self::assertNull($line->clip);
    }

    #[TestWith(['paint', 70])]
    #[TestWith(['content', 70])]
    #[TestWith(['layout', null])]
    #[TestWith(['style', null])]
    public function testGeneratedBlocksInheritContainmentFromTheOriginatingElement(string $contain, ?int $right): void
    {
        $css = 'p {contain:'.$contain.'} p::before {content:"A";display:block;width:60px;contain:inherit}';
        [[$label, $line]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertSame($right, $label->clip?->right);
        self::assertSame($right === null ? null : 150, $line->clip?->right);
    }

    public function testGeneratedBlocksInheritComputedContainmentSeparatelyFromAutomaticVisibility(): void
    {
        $css = 'p {content-visibility:auto} p::before {content:"A";display:block;width:60px;contain:inherit}';
        [[$label, $line]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertEquals(new Clip(10, 10, 150, 50), $label->clip);
        self::assertEquals($line->clip, $label->clip);
    }

    public function testPrefixAndSuffixContainmentValuesAreIndependent(): void
    {
        $css = 'p::before,p::after {display:block;contain:paint;width:80px}'
            .'p::before {content:"A";contain:none} p::after {content:"C"}';
        [[$prefix, $body, $suffix]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertNull($prefix->clip);
        self::assertNull($body->clip);
        self::assertEquals(new Clip(10, 50, 90, 70), $suffix->clip);
    }

    #[TestWith(['p {--c:paint} p::before {contain:var(--c)}', true])]
    #[TestWith(['p::before {contain:var(--missing,content)}', true])]
    #[TestWith(['p::before {contain:paint!important;contain:none}', true])]
    #[TestWith(['p::before {contain:paint;contain:initial}', false])]
    #[TestWith(['p::before {contain:paint;contain:unset}', false])]
    #[TestWith(['p::before {contain:paint;contain:revert}', false])]
    #[TestWith(['@layer a {p::before {contain:paint}} p::before {contain:revert-layer}', true])]
    #[TestWith(['@supports (contain:paint) {p::before {contain:paint}}', true])]
    #[TestWith(['@media screen {p::before {contain:paint}}', false])]
    public function testTheWinningContainmentDeclarationAppliesToGeneratedContent(string $rule, bool $clips): void
    {
        $css = 'p::before {display:block;content:"A"}'.$rule;
        [[$label]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertSame($clips, $label->clip !== null);
    }

    public function testGeneratedListItemsUpdateTheSurroundingCounter(): void
    {
        $css = 'ol::before,ol::after {display:list-item;contain:style} ol::before {content:"A"} ol::after {content:"C"}';
        $this->assertPdfPages($css, '<ol><li>B</li></ol>', ['1.A2.B3.C']);
        $this->assertPdfPages($css, '<ol reversed><li>B</li></ol>', ['3.A2.B1.C']);
    }

    #[TestWith(['style', '[AB'])]
    #[TestWith(['style layout', '[AB'])]
    #[TestWith(['none', '[A]B'])]
    #[TestWith(['layout', '[A]B'])]
    public function testAContainedMarkerCannotChangeTheSurroundingQuoteDepth(string $value, string $expected): void
    {
        $css = 'ol {quotes:"[" "]"} ol::before {display:list-item;contain:'.$value.';content:"A" close-quote}'
            .'ol::before::marker {content:open-quote}';
        $this->assertPdfPages($css, '<ol>B</ol>', [$expected]);
    }

    public function testGeneratedTextUsesTheSurroundingQuoteDepth(): void
    {
        $css = 'p {quotes:"[" "]" "(" ")"} p::before {content:open-quote;contain:style}'
            .'p::after {content:close-quote;contain:content}';
        $this->assertPdfPages($css, '<p><q>A</q></p>', ['[(A)]']);
    }

    public function testGeneratedBlocksCanBreakAcrossPages(): void
    {
        $css = 'p::before {display:block;contain:content;width:60px;content:"Orders Fees"}';
        $pages = $this->pages('A<p>B</p>', $css, '@page {size:120px 40px;margin:0}');
        self::assertSame([[['A', 0, 14], ['Orders', 0, 34]], [['Fees', 0, 14], ['B', 0, 34]]], $this->lines($pages));
        self::assertEquals(new Clip(0, 20, 60, 40), $pages[0][1]->clip);
        self::assertEquals(new Clip(0, 0, 60, 20), $pages[1][0]->clip);
        self::assertNull($pages[1][1]->clip);
    }

    public function testAForcedPageBreakAppliesToThePrefix(): void
    {
        $css = 'p::before {display:block;contain:layout;content:"A";break-before:page}';
        $this->assertPdfPages($css, 'X<p>B</p>', ['X', 'AB']);
    }

    public function testAnEmptyContainedBlockRetainsItsBorders(): void
    {
        $css = 'p::after {display:block;contain:content;content:"";border-bottom:2px solid red}';
        [[$line, $border]] = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertNull($line->clip);
        self::assertEquals(new Rectangle('ff0000', 10, 30, 140, 2), $border);
    }

    public function testAConditionalPrefixContributesToLayoutOnlyWhenItGeneratesContent(): void
    {
        $css = 'p::before {display:block;contain:paint;content:attr(data-code raw-string);height:20px}';
        $pages = $this->pages('<p>A</p><p data-code=B>C</p>', $css, self::SHEET);
        self::assertSame([[['A', 10, 24], ['B', 10, 44], ['C', 10, 64]]], $this->lines($pages));
    }

    public function testBookmarkLabelsIncludeTheFullTextOfClippedGeneratedContent(): void
    {
        $css = 'h2::before {'.self::LABEL.';contain:paint} h2 {bookmark-label:content(before)}';
        $html = '<style>'.$css.'</style><h2 data-code=ABCDEFGHIJ>Orders</h2>';
        self::assertStringContainsString('/Title <'.bin2hex('ABCDEFGHIJ').'>', Pdf::html($html)->output());
    }

    #[TestWith(['li::marker'])]
    #[TestWith(['ol::before::marker'])]
    #[TestWith(['ol::after::marker'])]
    public function testContainmentCannotBeSetDirectlyOnTheMarker(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$selector.' {contain:paint}</style><ol><li>A</li></ol>');
    }

    public function testCrossReferencesUseTheOriginalTextOfGeneratedBlocks(): void
    {
        $css = 'p::before {display:block;content:target-text("#x",after);width:60px;contain:paint}'
            .'div::after {content:"Orders Fees"}';
        $pages = $this->pages('<p>A</p><div id=x>B</div>', $css, self::SHEET);
        self::assertSame(['Orders', 'Fees', 'A', 'BOrders Fees'], array_column($pages[0], 'text'));
        self::assertEquals(new Clip(10, 10, 70, 50), $pages[0][0]->clip);
        self::assertNull($pages[0][2]->clip);
    }

    #[TestWith(['paint paint'])]
    #[TestWith(['layout content'])]
    #[TestWith(['style none'])]
    #[TestWith(['size'])]
    public function testInvalidContainmentDeclarationsAreRejected(string $contain): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p::before {contain:'.$contain.'}}</style><p>A</p>');
    }

    public function testStyleContainmentDoesNotResetTheGeneratedListItemsOwnCounter(): void
    {
        $css = 'body {counter-reset:n} p::before,p::after {contain:style;counter-increment:n;content:counter(n)}';
        $this->assertPdfPages($css, '<p>A</p><p>B</p>', ['1A23B4']);
    }

    public function testQuoteNestingInTheMarkerStartsAtTheSurroundingDepth(): void
    {
        $css = 'body {quotes:"[" "]" "(" ")"} div::before {content:open-quote} div::after {content:close-quote}'
            .'ol {contain:style} ol::before {display:list-item;contain:inherit;content:"A" close-quote}'
            .'ol::before::marker {content:open-quote}';
        $this->assertPdfPages($css, '<div><ol>B</ol></div>', ['[(A]B]']);
    }
}
