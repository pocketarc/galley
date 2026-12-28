<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedTargetTest extends PaginationTestCase
{
    private const string REFERENCES = 'target-counter("#x",page) target-text("#x",first-letter)';
    private const string NEXT = '#x {break-before:page}';
    private const string FEES = '<div id=x>Fees</div>';

    private function needsMeasurement(string $css, string $body): bool
    {
        $document = Markup::parse('<style>'.$css.'</style>'.$body.self::FEES);

        return (new Stylesheet($document, new Paper()))->hasLayoutTargets();
    }

    #[TestWith(['', '<p hidden>A</p>'])]
    #[TestWith(['', '<p hidden=until-found>A</p>'])]
    #[TestWith(['p {display:none}', '<p>A</p>'])]
    #[TestWith(['p {content-visibility:hidden}', '<p>A</p>'])]
    #[TestWith(['', '<section hidden><p>A</p></section>'])]
    #[TestWith(['section {content-visibility:hidden}', '<section><p>A</p></section>'])]
    #[TestWith(['', '<details><summary>Orders</summary><p>A</p></details>'])]
    #[TestWith(['p::before,p::after {display:none}', '<p>A</p>'])]
    #[TestWith(['p::before,p::after {display:block;content-visibility:hidden}', '<p>A</p>'])]
    #[TestWith(['p::before,p::after {display:var(--box,none)}', '<p>A</p>'])]
    public function testNoExtraLayoutPassForHiddenPrefixesAndSuffixes(string $rule, string $body): void
    {
        $css = $rule.'p::before,p::after {content:'.self::REFERENCES.'}';
        self::assertFalse($this->needsMeasurement($css, $body));
        self::assertSame(Pdf::html('<style>'.$rule.'</style>'.$body.self::FEES)->output(),
            Pdf::html('<style>'.$css.'</style>'.$body.self::FEES)->output());
    }

    #[TestWith(['', '<p>A</p>'])]
    #[TestWith(['p {display:list-item;display:block}', '<p>A</p>'])]
    #[TestWith(['li {display:flow-root}', '<ol><li>A</li></ol>'])]
    #[TestWith(['li {content-visibility:hidden}', '<ol><li>A</li></ol>'])]
    #[TestWith(['', '<ol hidden><li>A</li></ol>'])]
    #[TestWith(['summary {display:block}', '<details><summary>A</summary></details>'])]
    public function testNoExtraLayoutPassForUnusedMarkers(string $rule, string $body): void
    {
        self::assertFalse($this->needsMeasurement($rule.'::marker {content:'.self::REFERENCES.'}', $body));
    }

    #[TestWith([''])]
    #[TestWith(['display:list-item'])]
    #[TestWith(['display:list-item;content:none'])]
    #[TestWith(['display:list-item;content:normal'])]
    #[TestWith(['display:none;content:"A"'])]
    #[TestWith(['display:block;content:"A"'])]
    #[TestWith(['display:list-item;content:attr(title raw-string)'])]
    #[TestWith(['display:list-item;content:attr(data-code,attr(title raw-string))'])]
    #[TestWith(['display:list-item;content:"A";content-visibility:hidden'])]
    public function testNoExtraLayoutPassForMissingGeneratedListItems(string $rule): void
    {
        $css = $rule === '' ? '' : 'p::before,p::after {'.$rule.'}';
        $css .= 'p::before::marker,p::after::marker {content:'.self::REFERENCES.'}';
        self::assertFalse($this->needsMeasurement($css, '<p>B</p>'));
    }

    #[TestWith(['p::after', '', '<p>A</p>'])]
    #[TestWith(['p::after', 'p {display:block}', '<p hidden>A</p>'])]
    #[TestWith(['p::after', 'p {content-visibility:auto}', '<p hidden=until-found>A</p>'])]
    #[TestWith(['p::before', '', '<details open><summary>Orders</summary><p>A</p></details>'])]
    #[TestWith(['p::after', 'details::details-content {content-visibility:visible}', '<details><p>A</p></details>'])]
    #[TestWith(['li::marker', '', '<ol><li>A</li></ol>'])]
    #[TestWith(['summary::marker', '', '<details><summary>A</summary></details>'])]
    #[TestWith(['p::marker', 'p {display:var(--d,list-item)}', '<p>A</p>'])]
    #[TestWith(['p::marker', 'p {display:flow-root list-item;list-style:none}', '<p>A</p>'])]
    #[TestWith(['p::before::marker', 'p::before {display:list-item;content:""}', '<p>A</p>'])]
    #[TestWith(['p::after::marker', 'p::after {display:list-item;content:attr(title raw-string)}', '<p title="">A</p>'])]
    #[TestWith(['q::before::marker', 'q::before {display:list-item}', '<q>A</q>'])]
    #[TestWith(['q::after::marker', 'q::after {display:list-item}', '<q>A</q>'])]
    public function testGalleyRequestsTargetsForPrintedReferences(string $side, string $rule, string $body): void
    {
        $css = self::NEXT.$rule.$side.' {content:'.self::REFERENCES.'}';
        self::assertTrue($this->needsMeasurement($css, $body));
        $html = '<style>'.$css.'</style>'.$body.self::FEES;
        self::assertSame(Pdf::html(str_replace(self::REFERENCES, '"2F"', $html))->output(), Pdf::html($html)->output());
    }

    public function testGalleyCanUseHiddenBoxesAsRunningTitles(): void
    {
        $css = self::NEXT.'@page {@top-center {content:string(t)}} section {display:none;'
            .'string-set:t "Top " target-counter("#x",page)} section::after {content:'.self::REFERENCES.'}';
        $body = '<section>A</section><p>Orders</p>';
        self::assertTrue($this->needsMeasurement($css, $body));
        $this->assertPdfPages($css, $body.self::FEES, ['OrdersTop 2', 'FeesTop 2']);
    }

    public function testMarkerTargetLookupDependsOnTheRequiredAttribute(): void
    {
        $css = 'p::before {display:list-item;content:attr(data-code,attr(title raw-string))}'
            .'p::before::marker {content:'.self::REFERENCES.'}';
        self::assertFalse($this->needsMeasurement($css, '<p>A</p>'));
        self::assertTrue($this->needsMeasurement($css, '<p title="B">A</p>'));
        self::assertTrue($this->needsMeasurement($css, '<p data-code="X">A</p>'));
    }

    public function testNoExtraLayoutPassForAnUnusedAttributeFallback(): void
    {
        $css = 'li::marker {content:attr(title,'.self::REFERENCES.')}';
        self::assertFalse($this->needsMeasurement($css, '<ol><li title="B">A</li></ol>'));
        self::assertTrue($this->needsMeasurement($css, '<ol><li>A</li></ol>'));
    }

    public function testCountersArePreservedForVisibleReferences(): void
    {
        $css = 'body {counter-reset:n 1} #x {counter-increment:n} p::after {content:target-counter("#x",n)}';
        $this->assertPdfPages($css, '<p hidden>B</p><p>A</p>'.self::FEES, ['A2Fees']);
    }

    public function testGalleyRejectsInvalidLeaderDeclarations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p::before {content:leader(dotted) '.self::REFERENCES.'}</style><p hidden>A</p>'.self::FEES);
    }

    public function testTheSameRuleCanMatchVisibleAndHiddenItems(): void
    {
        $css = self::NEXT.'p::after {content:'.self::REFERENCES.'}';
        $this->assertPdfPages($css, '<p hidden>X</p><p>A</p><p hidden=until-found>B</p>'.self::FEES, ['A2F', 'Fees']);
    }
}
