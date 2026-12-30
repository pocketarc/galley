<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

abstract class PaginationTestCase extends TestCase
{
    private const string PAGES = '@page :right { size:112px 48px; margin:4px 8px }'
        .'@page :left { size:104px 96px; margin:8px 4px }';

    protected const string TALL_RIGHT = '@page { size:96px 40px; margin:0 }'
        .'@page :right { height:80px } @page :first { height:40px }';

    protected function assertPdfPages(string $rules, string $body, array $expected): void
    {
        $pdf = Pdf::html('<style>'.$rules.'</style>'.$body);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('/<([0-9a-f]+)> Tj/i', $stream, $lines);
            $pages[] = implode(array_map(static fn (string $hex) => rtrim(hex2bin($hex), ' '), $lines[1]));
        }
        self::assertSame($expected, $pages);
    }

    protected function structure(string $pdf, array $pageSizes): array
    {
        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $pdf, $matches);
        $objects = array_combine($matches[1], $matches[2]);
        self::assertSame(1, preg_match('~/Type /StructTreeRoot /K (\d+) 0 R /ParentTree (\d+) 0 R~', $pdf, $tree));
        $pages = array_fill(0, count($pageSizes), []);
        $structure = $this->element($objects, $tree[1], $pages);
        self::assertSame($pageSizes, array_map('count', $pages));
        $pairs = [];
        foreach ($pages as $index => $references) {
            $pairs[] = $index.' ['.implode(' ', $references).']';
        }
        self::assertSame('<< /Nums ['.implode(' ', $pairs).'] >>', $objects[$tree[2]]);

        return $structure;
    }

    private function element(array $objects, string $id, array &$pages): array|string
    {
        self::assertSame(1, preg_match('~/S /(\w+) /P \d+ 0 R.* /K \[(.*)\]~', $objects[$id], $match));
        [, $role, $kids] = $match;
        if (preg_match_all('~/Type /MCR /Pg (\d+) 0 R /MCID (\d+)~', $kids, $fragments, PREG_SET_ORDER)) {
            foreach ($fragments as [, $page, $mcid]) {
                self::assertSame(1, preg_match('~/StructParents (\d+) ~', $objects[$page], $index));
                self::assertSame(sprintf('%d', count($pages[$index[1]] ?? [])), $mcid);
                self::assertSame(1, preg_match('~/Contents (\d+) 0 R~', $objects[$page], $stream));
                self::assertStringContainsString("/{$role} << /MCID {$mcid} >> BDC", $objects[$stream[1]]);
                $pages[$index[1]][] = $id.' 0 R';
            }

            return $role;
        }

        $children = [$role];
        preg_match_all('~(\d+) 0 R~', $kids, $refs);
        foreach ($refs[1] as $child) {
            self::assertStringContainsString("/P {$id} 0 R ", $objects[$child]);
            $children[] = $this->element($objects, $child, $pages);
        }

        return $children;
    }

    protected function pages(string $body, string $css = '', string $pageRules = self::PAGES): array
    {
        $html = '<style>'.$pageRules.$css.'</style>'.$body;

        return iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
    }

    protected function lines(array $pages): array
    {
        $lines = [];
        foreach ($pages as $index => $items) {
            $lines[$index] = [];
            foreach ($items as $item) {
                if ($item instanceof TextLine) {
                    $lines[$index][] = [$item->text, $item->leftPx, $item->baselinePx];
                }
            }
        }

        return $lines;
    }
}
