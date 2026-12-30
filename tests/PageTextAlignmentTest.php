<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageTextAlignmentTest extends PaginationTestCase
{
    private function position(string $page, string $box, string $root = ''): array
    {
        $html = '<style>html {'.$root.'} @page {font:20px/24px Courier; size:120px 100px; margin:30px 0;'
            .$page.'; @top-right {content:"A B";'.$box.'}}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        [$line] = iterator_to_array((new MarginLayout(null))->lines($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));

        return [$line->leftPx, $line->wordSpacingPx, $line->letterSpacingPx];
    }

    #[TestWith(['text-align', 8, 5])]
    #[TestWith(['text-align-all', 7, 5])]
    #[TestWith(['text-align-last', 8, 5])]
    #[TestWith(['text-justify', 4, 3])]
    public function testUpstreamExamplesOnPagesAndInMarginBoxes(string $name, int $valid, int $invalid): void
    {
        foreach (['valid' => $valid, 'invalid' => $invalid] as $kind => $count) {
            $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/parsing/'.$name.'-'.$kind.'.html');
            self::assertIsString($source);
            preg_match_all('/test_'.$kind.'_value\("'.$name.'", "([^"]+)"/', $source, $values);
            self::assertCount($count, $values[1]);
            foreach ($values[1] as $value) {
                $rule = $name.':'.$value;
                if ($kind === 'invalid') {
                    foreach ([$rule, '@top-center {'.$rule.'}'] as $css) {
                        try {
                            Pdf::html('<style media="screen">@page {'.$css.'}</style>X');
                            self::fail($css);
                        } catch (InvalidArgumentException $error) {
                            self::assertStringContainsString('declaration', $error->getMessage(), $css);
                        }
                    }
                    continue;
                }
                $prefix = $name === 'text-justify' ? 'text-align:justify-all;' : 'text-align:left;';
                $expected = match ($value) {
                    'auto' => $name === 'text-justify' ? [0, 84, 0] : [0, 0, 0],
                    'right', 'end' => [84, 0, 0],
                    'none', 'center' => [42, 0, 0],
                    'inter-word', 'justify-all' => [0, 84, 0],
                    'inter-character' => [0, 0, 42],
                    'justify' => $name === 'text-align-last' ? [0, 84, 0] : [0, 0, 0],
                    'match-parent' => [42, 0, 0],
                    'left', 'start' => [0, 0, 0],
                    default => self::fail($rule),
                };
                $parent = $name === 'text-align-last' ? 'text-align-last:center' : 'text-align:center';
                self::assertEquals($expected, $this->position($prefix.$rule, 'text-align:inherit', $parent), $rule);
                self::assertEquals($expected, $this->position($parent, $prefix.$rule), $rule);
            }
        }
    }

    #[TestWith(['', 84, 0, 0])]
    #[TestWith(['text-align:initial', 0, 0, 0])]
    #[TestWith(['text-align:inherit; content:"X"', 54, 0, 0])]
    #[TestWith(['text-align:inherit; text-justify:inter-word; content:"AB"', 48, 0, 0])]
    #[TestWith(['text-align:inherit', 0, 0, 42])]
    #[TestWith(['text-align:unset; text-justify:initial', 0, 84, 0])]
    #[TestWith(['text-align:match-parent; text-justify:none', 42, 0, 0])]
    #[TestWith(['text-align-all:inherit', 42, 0, 0])]
    #[TestWith(['text-align-last:inherit', 0, 0, 42])]
    #[TestWith(['text-align-last:justify; text-align:right', 84, 0, 0])]
    #[TestWith(['text-align-last:justify !important; text-align:right', 0, 0, 42])]
    #[TestWith(['text-align:justify-all; text-align-last:initial', 0, 0, 0])]
    #[TestWith(['text-align:justify-all; text-justify:distribute; letter-spacing:2px; word-spacing:4px', 0, 4, 40])]
    public function testEachLonghandCascadesIndependently(string $box, int $left, int $word, int $letter): void
    {
        $page = 'text-align:center; text-align-last:justify; text-justify:inter-character';
        self::assertEquals([$left, $word, $letter], $this->position($page, $box, 'text-align:left'));
    }

    public function testThePageCanResetTheRootJustificationMethodWithoutResettingAlignment(): void
    {
        $root = 'text-align:justify-all; text-justify:inter-character';
        self::assertEquals([0, 84, 0], $this->position('text-justify:initial', 'text-align:inherit', $root));
        self::assertEquals([0, 0, 42], $this->position('text-justify:unset', 'text-align:inherit', $root));
        self::assertEquals([0, 0, 0], $this->position('text-align:initial', 'text-align:inherit', $root));
    }

    public function testNamedPageAlignmentChangesDoNotMoveTheBody(): void
    {
        $html = '<style>html {text-align:center} body {text-align:left} @page {size:120px 100px; margin:30px 0;'
            .'font:20px/24px Courier; @top-left {content:"A B"; text-align:inherit}}'
            .'@page Report {text-align:right} @page Report:left {text-align:justify-all}'
            .'p {page:Report} p + p {break-before:page}</style><p>X</p><p>Y</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams));
        self::assertStringContainsString('63.00 59.25 Tm <412042> Tj', $streams[1][0]);
        self::assertStringContainsString('0.00 59.25 Tm 63.000000 Tw <412042> Tj', $streams[1][1]);
        foreach (['X', 'Y'] as $i => $text) {
            self::assertStringContainsString('0.00 42.00 Tm <'.bin2hex($text).'> Tj', $streams[1][$i]);
        }
    }

    public function testHeaderWordsAndFooterCharactersFillTheSameWidth(): void
    {
        $path = __DIR__.'/../proof/fixtures/page-text-alignment-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(Pdf::html($ref)->output(), $bytes);
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream$/ms', $bytes, $streams));
        $flow = Flow::read($html, new Paper());
        $layout = new MarginLayout(null);
        foreach ($pdf->papers as $i => $paper) {
            $stream = $streams[1][$i];
            self::assertSame(2, substr_count($stream, '/Artifact << /Type /Pagination >> BDC'));
            self::assertStringContainsString('30.00 88.50 Tm 22.500000 Tw <4120422043> Tj', $stream);
            $counter = bin2hex('P'.($i + 1));
            self::assertStringContainsString("30.00 10.50 Tm 31.500000 Tc <{$counter}> Tj\n0 Tc\n<58> Tj", $stream);
            $boxes = $flow->marginsFor('', $i)['boxes'];
            [$header, $footer] = iterator_to_array($layout->lines($paper, $boxes, ['page' => $i + 1, 'pages' => 2]));
            self::assertSame(['A B C', 'P'.($i + 1).'X'], [$header->text, $footer->text]);
            self::assertEquals([40, 26, 30, 0],
                [$header->leftPx, $header->baselinePx, $header->wordSpacingPx, $header->letterSpacingPx]);
            self::assertEquals([40, 130, 0, 42],
                [$footer->leftPx, $footer->baselinePx, $footer->wordSpacingPx, $footer->letterSpacingPx]);
        }
    }
}
