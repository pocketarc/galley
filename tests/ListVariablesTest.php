<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class ListVariablesTest extends PaginationTestCase
{
    private function compare(string $css, string $reference, string $body = '<p>X</p>'): void
    {
        $pdf = static fn (string $style) => Pdf::html('<style>'.$style.'</style>'.$body)->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    public function testListStyleVariablesPreserveLonghandOverrides(): void
    {
        $this->compare('ol{--m:upper-roman inside;list-style:var(--m);list-style-type:var(--t,decimal);list-style-image:var(--img,none)}',
            'ol{list-style:decimal inside}', '<ol><li>X</li></ol>');
        $this->compare('ol{--m:"A; B " inside;list-style-position:var(--p,outside)!important;list-style:var(--m)}',
            'ol{list-style:"A; B " outside}', '<ol><li>X</li></ol>');
    }

    public function testVariablesSelectNamedAndInlineCounterStyles(): void
    {
        $body = '<ol><li>A</li><li>B</li></ol>';
        $style = '@counter-style Step{system:extends decimal;pad:2 "0"}';
        $this->compare('ol{--style:Step inside;list-style:var(--style)}'.$style, 'ol{list-style:Step inside}'.$style, $body);
        $this->compare('ol{list-style-type:var(--t,symbols(cyclic "!" "?"))}', 'ol{list-style-type:symbols(cyclic "!" "?")}', $body);
    }

    public function testVariablesSetCounterNamesAndAmounts(): void
    {
        $this->compare('body{--name:Counter;counter-reset:var(--name) 5}p{--inc:2;counter-increment:var(--name) var(--inc)}'
            .'p::before{content:counter(Counter)}', 'p::before{content:"7"}');
        $this->compare('p{--set:a 2 b 3;counter-set:var(--set)}p::before{content:counter(a) "/" counter(b)}',
            'p::before{content:"2/3"}');
    }

    public function testReversedCountersCountVisibleIncrementsAfterSubstitution(): void
    {
        $this->compare('body{--reset:reversed(step);counter-reset:var(--reset)}p{counter-increment:var(--inc,step -1)}'
            .'p::before{content:counter(step)}', 'p:first-child::before{content:"2"}p:last-child::before{content:"1"}',
            '<p>X</p><p hidden>B</p><p>Y</p>');
    }

    public function testPseudoElementsCanSetCounterVariables(): void
    {
        $this->compare('p::before{--s:step 2;counter-set:var(--s);content:counter(step)}', 'p::before{content:"2"}');
        $this->compare('p::before{--s:reversed(step);counter-reset:var(--s);content:""}'
            .'p::after{counter-increment:var(--x,step -1);content:counter(step)}',
            'p::before{content:""}p::after{content:"1"}');
    }

    public function testPageCounterVariablesPreserveTheDefaultIncrement(): void
    {
        $end = ';@top-left{content:counter(page) "/" counter(part)}}p+p{break-before:page}';
        $body = '<p>A</p><p>B</p>';
        $this->compare('p{--x:pages;counter-set:var(--x)}@page{@top-left{--x:page;counter-increment:var(--x);'
            .'content:counter(page) "/" counter(pages)}}p+p{break-before:page}',
            '@page{@top-left{counter-increment:page;content:counter(page) "/" counter(pages)}}p+p{break-before:page}', $body);
        $this->compare(':root{--step:part 2}@page{counter-increment:var(--step)'.$end,
            '@page{counter-increment:part 2 page 1'.$end, $body);
        $this->compare('@page{--step:page 2;counter-increment:var(--step)'.$end,
            '@page{counter-increment:page 2'.$end, $body);
        $this->compare('@page{counter-increment:page 9;counter-increment:var(--missing)'.$end,
            '@page{counter-increment:page 1'.$end, $body);
        $this->compare('@page:first{--n:page 6;counter-reset:var(--n)}@page:left{counter-set:var(--x,page 10)}@page{counter-increment:none'.$end,
            '@page:first{counter-reset:page 6}@page:left{counter-set:page 10}@page{counter-increment:none'.$end, $body);
    }

    public function testMissingVariablesRestoreListAndCounterDefaults(): void
    {
        $this->compare('ol{list-style:decimal inside}li{list-style:upper-alpha;list-style:var(--absent)}',
            'ol{list-style:decimal inside}', '<ol><li>X</li></ol>');
        foreach (['initial', 'unset', '\69 nitial', '\75 nset', 'var(--absent)'] as $value) {
            foreach (['counter-reset', 'counter-set', 'counter-increment'] as $name) {
                $this->compare("p{{$name}:x 5;{$name}:{$value}}p::before{content:counter(x)}", 'p::before{content:"0"}');
                $this->compare("@page{{$name}:page 7;{$name}:{$value};@top-left{content:counter(page)}}",
                    '@page{@top-left{content:counter(page)}}');
            }
        }
    }

    #[TestWith(['ol{--m:url(x);list-style-image:var(--m)}'])]
    #[TestWith(['ol{--m:upper-roman decimal;list-style:var(--m)}'])]
    #[TestWith(['ol{--m:middle;list-style-position:var(--m)}'])]
    #[TestWith(['ol{--m:unknown;list-style-type:var(--m)}'])]
    #[TestWith(['p{--x:page;counter-increment:var(--x)}'])]
    #[TestWith(['p{--x:pages 2.5;counter-set:var(--x)}'])]
    #[TestWith(['@page{@top-left{--x:page 2.5;counter-increment:var(--x)}}'])]
    #[TestWith(['p{--x:initial 2;counter-reset:var(--x)}'])]
    #[TestWith(['p::before{--x:3px;counter-set:step var(--x);content:"X"}'])]
    #[TestWith(['@page{--x:reversed(step);counter-reset:var(--x)}'])]
    #[TestWith(['li::marker{--x:step;counter-increment:var(--x)}'])]
    public function testInvalidListAndCounterValuesFailAfterSubstitution(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>X</p><ol><li>Y</li></ol>');
    }

    public function testInsideMarkersFitExactlyAtTheFractionalBoundary(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/list-variables-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['AB', 40.8, 26], ['', 40.8, 46], ['AB', 12, 66], ['2. Pack', 12, 86], ['1. Ship', 12, 106]]],
            $this->lines($pages));
        self::assertSame('1.', $pages[0][0]->markers[0]->text);
        self::assertSame('2.', $pages[0][1]->markers[0]->text);
        self::assertSame([], $pages[0][2]->markers);
    }

    public function testListVariablesMatchTheReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/list-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        [$lines] = $this->pages($html, '', '');
        $rows = [];
        foreach ($lines as $line) {
            $marker = $line->markers[0] ?? null;
            $text = $marker === null ? $line->text : rtrim($marker->text.' '.$line->text);
            $rows[] = [$text, $marker->leftPx ?? $line->leftPx, $line->baselinePx];
        }
        self::assertSame($this->lines($this->pages($reference, '', '')), [$rows]);
    }

    #[TestWith(['list-style', 17])]
    #[TestWith(['list-style-position', 2])]
    #[TestWith(['counter-reset', 15])]
    #[TestWith(['counter-increment', 9])]
    #[TestWith(['counter-set', 9])]
    public function testListAndCounterDeclarationsFromWebPlatformTests(string $property, int $expected): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-lists/parsing/'.$property.'-valid.html');
        self::assertIsString($source);
        preg_match_all("/^test_valid_value\\('{$property}', '([^']+)'/m", $source, $cases);
        $count = 0;
        foreach ($cases[1] as $input) {
            $value = str_replace('\\\\', '\\', $input);
            if (preg_match('/url\(|gradient\(|cqw/', $value)) {
                continue;
            }
            $start = '@counter-style outside{symbols:X}ol{'.$property.':';
            $end = '}li::after{content:counter(chapter) " " counter(section) " " counter(first) " " counter(a) " " counter(a\ 8)}';
            $this->compare(':root{--value:'.$value.'}'.$start.'var(--value)'.$end, $start.$value.$end,
                '<ol><li>A</li><li>B</li></ol>');
            ++$count;
        }
        self::assertSame($expected, $count);
    }
}
