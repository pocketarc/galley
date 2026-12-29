<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ContentVariablesTest extends TestCase
{
    private function compare(string $css, string $reference, string $body = '<p>X</p>'): void
    {
        $pdf = static fn (string $style) => Pdf::html('<style>'.$style.'</style>'.$body)->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    public function testVariablesJoinQuotedStringsAcrossStyleElements(): void
    {
        $input = '<style>:root{--a:"A; B!";--b:"C"}</style><style>p::before{content:var(--a) " " var(--b)}</style><p>X</p>';
        self::assertSame(Pdf::html('<p>A; B! CX</p>')->output(), Pdf::html($input)->output());
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-variables/variable-reference-12.html');
        self::assertIsString($html);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame('hello there', $lines[1]->text);
    }

    public function testGeneratedLabelsReadAttributesAndCountersOnEachElement(): void
    {
        $this->compare(':root{--label:attr(data-id) " " counter(n) ". "}p{counter-increment:n}p::before{content:var(--label)}',
            'p{counter-increment:n}p::before{content:attr(data-id) " " counter(n) ". "}',
            '<p data-id=A>X</p><p data-id=B>Y</p>');
    }

    public function testListMarkersCanUseVariablesOrRestoreTheDefault(): void
    {
        $this->compare('ol{--m:"(" counter(list-item) ") "}li::marker{content:var(--m)}',
            'li::marker{content:"(" counter(list-item) ") "}', '<ol><li>X</li><li>Y</li></ol>');
        $this->compare('li::marker{content:none;content:var(--absent)}', '', '<ol><li>X</li></ol>');
        $this->compare('ol::before{display:list-item;content:"A";--m:counter(list-item) ") "}ol::before::marker{content:var(--m)}',
            'ol::before{display:list-item;content:"A"}ol::before::marker{content:counter(list-item) ") "}', '<ol><li>X</li></ol>');
    }

    public function testMissingVariablesRemoveGeneratedBoxes(): void
    {
        $this->compare('p::before{content:"A";content:var(--absent)}p::after{content:var(--x,none)}'
            .'@page{@top-left{content:"X";content:var(--absent)}}', '');
        $this->compare('p::before{--a:var(--a);content:var(--a,"Y")}', 'p::before{content:"Y"}');
    }

    public function testPageContentVariablesUseTheSelectedCounterStyle(): void
    {
        $this->compare('@page{--s:Step;--label:counter(page,var(--s));@top-left{content:var(--label)}}'
            .'@counter-style Step{system:extends decimal;pad:2 "0"}',
            '@counter-style Step{system:extends decimal;pad:2 "0"}@page{@top-left{content:counter(page,Step)}}');
        $this->compare('@page{--c:counter(page,lower-roman);@top-left{content:var(--c)}}',
            '@page{@top-left{content:counter(page,lower-roman)}}');
    }

    public function testPageContentVariablesReadRunningStrings(): void
    {
        $this->compare('p{string-set:n content()}@page{--label:string(n);@top-left{content:var(--label)}}',
            'p{string-set:n content()}@page{@top-left{content:string(n)}}');
    }

    public function testVariableLeadersAreLimitedToInlineSuffixes(): void
    {
        $this->compare('p{--l:leader(dotted) "12"}p::after{content:var(--l)}', 'p::after{content:leader(dotted) "12"}');
    }

    public function testContentVariablesResolveCrossReferences(): void
    {
        $this->compare('a{--t:target-text(attr(href));--n:target-counter(attr(href),page)}a::after{content:" " var(--t) " " var(--n)}',
            'a::after{content:" " target-text(attr(href)) " " target-counter(attr(href),page)}',
            '<a href="#part">See</a><h2 id=part>Orders</h2>');
    }

    public function testVariablesInGeneratedContentFollowTheCascade(): void
    {
        $this->compare('p{--c:"A"}p::before{--c:"B";content:var(--c)}p::after{content:var(--x);content:"C"!important}',
            'p::before{content:"B"}p::after{content:"C"}');
        $this->compare('@supports (content:var(--s)){p::before{content:var(--s,"Y")}}', 'p::before{content:"Y"}');
    }

    #[TestWith(['p::before{--x:leader(dotted) "A";content:var(--x)}'])]
    #[TestWith(['li::marker{--x:leader(dotted) "A";content:var(--x)}'])]
    #[TestWith(['p::after{display:block;--x:leader(dotted) "A";content:var(--x)}'])]
    #[TestWith(['p::before{--a:counters(page);content:var(--a)}'])]
    #[TestWith(['p{--a:"X";content:var(--a)}'])]
    #[TestWith(['@page{@top-left{--a:attr(title);content:var(--a)}}'])]
    #[TestWith(['p::after{--s:"明";content:var(--s)}'])]
    #[TestWith(['@page{@top-left{--s:"明";content:var(--s)}}'])]
    public function testInvalidContentStillFailsAfterSubstitution(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>X</p><ol><li>Y</li></ol>');
    }

    public function testVariableContentMatchesTheReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/content-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        foreach (['Orders', '17. Apples / Open', 'Page 1 of 2', 'Returns', '21. Pears / Closed', 'Page 2 of 2'] as $label) {
            self::assertStringContainsString('<'.bin2hex($label).'> Tj', $pdf->output());
        }
    }
}
