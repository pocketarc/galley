<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use Dom\HTMLElement;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ReversedCounterTest extends TestCase
{
    #[TestWith(['not-list-item', 10])]
    #[TestWith(['not-list-item-start', 7])]
    #[TestWith(['list-item', 7])]
    #[TestWith(['list-item-start', 7])]
    public function testUpstreamReversedCounter(string $suffix, int $value): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-lists/';
        $streams = [];
        foreach (['counter-reset-reversed-'.$suffix.'.html', 'counter-'.$value.'-ref.html'] as $file) {
            $html = file_get_contents($path.$file);
            self::assertIsString($html);
            $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $matches);
            self::assertNotEmpty($matches[1]);
            self::assertStringContainsString('<'.bin2hex(strval($value)).'> Tj', implode('', $matches[1]));
            $streams[] = $matches[1];
        }
        self::assertSame($streams[1], $streams[0]);
    }

    public function testCountdownContinuesInPageTitlesAndBookmarks(): void
    {
        $path = __DIR__.'/../proof/fixtures/reversed-counters-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('~/Title <([0-9a-f]*)> /Parent ~', $pdf->output(), $labels);
        self::assertSame(['3. Pack', '2. Seal', '1. Send'], array_map(hex2bin(...), $labels[1]));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['reversed(n)', ['n -1', 'n -2', 'n 0'], [4, 2, 2]])]
    #[TestWith(['ReVeRsEd( n )', ['n -3', 'n 0', 'n -1'], [2, 2, 1]])]
    #[TestWith(['reversed(n)', ['n', 'n', 'n'], [-3, -2, -1]])]
    #[TestWith(['reversed(n)', ['n -3 n 1', 'n -2 n -1'], [6, 3]])]
    #[TestWith(['reversed(n)', ['n -3', 'n 1 n -1'], [3, 3]])]
    #[TestWith(['reversed(n)', ['n 0', 'none'], [0, 0]])]
    #[TestWith(['reversed(n) 11', ['n -1', 'n -2'], [10, 8]])]
    #[TestWith(['reversed(n)-2', ['n -1', 'n -2'], [-3, -5]])]
    #[TestWith(['reversed(n) 0', ['n -1'], [-1]])]
    #[TestWith(['reversed(n) n 8', ['n -1'], [7]])]
    #[TestWith(['n 8 reversed(n)', ['n -1'], [1]])]
    #[TestWith(['reversed(n) reversed(n)', ['n -1'], [1]])]
    #[TestWith(['reversed(n)', ['n -2147483648'], [-1]])]
    #[TestWith(['reversed(n)', ['n 2147483647'], [-1]])]
    #[TestWith(['reversed(n)', ['n -2147483647', 'n -2147483647'], [0, -2147483647]])]
    #[TestWith(['reversed(n)', ['n 2147483647', 'n 2147483647'], [-1, 2147483646]])]
    #[TestWith(['reversed(n)', ['n -2147483647 n -2147483647'], [-2147483647]])]
    #[TestWith(['reversed(n)', ['n 2147483647 n 2147483647'], [2147483646]])]
    #[TestWith(['reversed(n)', ['none', 'n -2147483648', 'n -2', 'n 1073741824'], [2, -2147483646, -2147483647 - 1, -1073741824]])]
    #[TestWith(['reversed(n)', ['none', 'n 2147483647 n 3', 'n -1073741824'], [-2, 2147483647, 1073741823]])]
    #[TestWith(['reversed(n) -2147483648', ['n -1', 'n 2'], [-2147483647 - 1, -2147483646]])]
    public function testAutomaticAndExplicitStarts(string $reset, array $steps, array $numbers): void
    {
        $html = '<style>body {counter-reset:'.$reset.'} p::before {content:counter(n)}</style>';
        $reference = '';
        foreach ($steps as $index => $step) {
            $html .= '<p style="counter-increment:'.$step.'"></p>';
            $reference .= '<p>'.$numbers[$index].'</p>';
        }
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testSetEndsTheCalculationAndUsesTheLastNonzeroStep(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:reversed(a) reversed(b) reversed(c)}
              p {counter-increment:a -1 b -2 c -3}
              p:before {content:counter(a) "/" counter(b) "/" counter(c)}
              .set {counter-increment:a -4 c 0; counter-set:a 20 a 6 b 7 c 0}
            </style>
            <p></p><p class="set"></p><p></p>
            HTML;
        self::assertSame(Pdf::html('<p>10/9/3</p><p>6/7/0</p><p>5/5/-3</p>')->output(), Pdf::html($html)->output());
    }

    public function testNestedAndSiblingResetsHaveIndependentStarts(): void
    {
        $html = <<<'HTML'
            <style>
              body, section:before, .restart {counter-reset:reversed(n)}
              section:before {content:""}
              p {counter-increment:n -1}
              p:before {content:counters(n,".")}
              .fixed:before {counter-reset:n 12}
            </style>
            <p></p><section><p></p><p></p></section><section class="fixed"><p></p></section>
            <p></p><p class="restart"></p><p></p><p class="restart"></p>
            HTML;
        $reference = '<p>2</p><section><p>2.2</p><p>2.1</p></section><section><p>2.11</p></section>'
            .'<p>1</p><p>1.2</p><p>1.1</p><p>1.1</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testOnlyGeneratedBoxesContributeAndQuotesAdvanceOnce(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:reversed(n); quotes:"[" "]" "(" ")"}
              p:before {counter-increment:n -1; content:open-quote attr(title raw-string) counter(n)}
              p:after {content:close-quote}
              .off:before {display:none}
              .empty:before {content:"";counter-increment:n -1}
              .empty:after {content:counter(n)}
              .absent:before {content:none}
              section {display:none}
            </style>
            <p title="A"></p><p>X</p><p class="off" title="X">Y</p><p class="absent" title="X">Z</p>
            <section><p title="B"></p></section><p class="empty"></p><p title="C"></p><q>D</q>
            HTML;
        $reference = '<p>[A3]</p><p>X</p><p>Y</p><p>Z</p><p>2</p><p>[C1]</p>[D]';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['body {counter-reset:reversed(n)} body {counter-reset:n 10}', 1, 'A9'])]
    #[TestWith(['body::before {content:""; counter-reset:reversed(n)} body::before {counter-reset:n 10}', 1, 'A9'])]
    #[TestWith(['body {counter-reset:reversed(n) n 10}', 1, 'A9'])]
    #[TestWith(['body::before {content:""; counter-reset:reversed(n) n 10}', 1, 'A9'])]
    #[TestWith(['body {counter-reset:n 10 reversed(n)}', 2, 'A1'])]
    #[TestWith(['body {counter-reset:reversed(n) !important} body {counter-reset:n 10}', 2, 'A1'])]
    #[TestWith(['body {counter-reset:reversed(n) reversed(m) m 10}', 2, 'A1'])]
    public function testOnlyWinningAutomaticResetsNeedACountingPass(string $css, int $visits, string $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$css
            .'p::before {content:attr(data-label raw-string) counter(n); counter-increment:n -1}</style><p data-label="A"></p>');
        $document->registerNodeClass(HTMLElement::class, CountedCounterElement::class);
        $paragraph = $document->querySelector('p');
        self::assertInstanceOf(CountedCounterElement::class, $paragraph);

        $sheet = new Stylesheet($document, new Paper());

        self::assertSame($visits, $paragraph->visits);
        self::assertSame($expected, $sheet->pseudoElements($paragraph)['before']['content'][1]->expand($paragraph));
    }

    public function testOnlyThePrefixHasAnAutomaticStartAfterTheCascade(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:reversed(outer)}
              body {counter-reset:outer 8}
              body::before {content:""; counter-reset:reversed(inner)}
              p::before {content:counter(outer) "." counter(inner); counter-increment:inner -1}
            </style>
            <p></p><p></p>
            HTML;
        self::assertSame(Pdf::html('<p>8.2</p><p>8.1</p>')->output(), Pdf::html($html)->output());
    }

    public function testTheCascadeDeterminesTheStartAndCountsOnlyWinningSteps(): void
    {
        $html = <<<'HTML'
            <style>
              @media print { body {counter-reset:reversed(Task) !important} }
              @media screen { p {counter-increment:Task -12 !important} }
              body {counter-reset:Task 9}
              p {counter-increment:Task -5}
              p {counter-increment:Task -1 task}
              p::before {content:counter(Task) "/" counter(task)}
            </style>
            <p></p><p></p>
            HTML;
        self::assertSame(Pdf::html('<p>2/1</p><p>1/2</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['counter-reset:reversed()'])]
    #[TestWith(['counter-reset:reversed(a b)'])]
    #[TestWith(['counter-reset:reversed (a)'])]
    #[TestWith(['counter-reset:reversed(reversed(x))'])]
    #[TestWith(['counter-reset:reversed(page)'])]
    #[TestWith(['counter-reset:reversed(pages)'])]
    #[TestWith(['counter-reset:reversed(InHeRiT)'])]
    #[TestWith(['counter-reset:reversed(n) 2147483648'])]
    #[TestWith(['counter-reset:reversed(n) -2147483649'])]
    #[TestWith(['counter-reset:reversed(n) 1foo'])]
    #[TestWith(['counter-increment:reversed(x)'])]
    #[TestWith(['counter-set:reversed(x)'])]
    public function testInvalidResetsFailInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {'.$css.'}</style><p>Heading</p>');
    }
}

final class CountedCounterElement extends HTMLElement
{
    public int $visits = 0;

    public function hasAttribute(string $qualifiedName): bool
    {
        // Galley checks a required attribute once per pass.
        // Counting these checks reveals repeat visits even when the output is identical.
        if ($qualifiedName === 'data-label') {
            ++$this->visits;
        }

        return parent::hasAttribute($qualifiedName);
    }
}
