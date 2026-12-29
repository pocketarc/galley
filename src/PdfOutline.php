<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Layout\TextLine;

final class PdfOutline
{
    private array $headings = [];

    public function add(
        int $structureId, int $level, int $pageId, float $left, float $top, TextLine $line,
    ): void {
        $this->headings[$structureId] ??= [
            'level' => $level,
            'page' => $pageId,
            'left' => $left,
            'top' => $top,
            'label' => '',
            'space' => false,
        ];
        $heading = &$this->headings[$structureId];
        if (strlen($heading['label']) > PdfWriter::MAX_STRING_BYTES) {
            return;
        }

        // A line break adds a space to the bookmark label only if it's
        // explicit or falls between words.
        if ($heading['space']) {
            $heading['label'] .= ' ';
        }
        $heading['space'] = $line->spaceAfter;

        // One byte past the limit distinguishes a trailing space from
        // more text without buffering the rest of the heading.
        $remaining = PdfWriter::MAX_STRING_BYTES + 1 - strlen($heading['label']);
        $heading['label'] .= substr($line->original ?? $line->text, 0, $remaining);
    }

    public function write(array &$objects): string
    {
        if ($this->headings === []) {
            return '';
        }

        $root = count($objects) + 1;
        $objects[$root] = '<< /Type /Outlines';
        $parents = [0 => $root];
        $first = $last = $counts = [];
        foreach ($this->headings as $structureId => $heading) {
            // When headings skip levels, the parent is the nearest preceding
            // heading with a smaller level number.
            $level = $heading['level'];
            while (count($parents) > 1 && array_key_last($parents) >= $level) {
                array_pop($parents);
            }
            $parent = $parents[array_key_last($parents)];
            $id = count($objects) + 1;
            $label = $heading['label'];
            if (strlen($label) > PdfWriter::MAX_STRING_BYTES) {
                $label = substr($label, 0, PdfWriter::MAX_STRING_BYTES - 3).'...';
            }
            $objects[$id] = sprintf(
                '<< /Title <%s> /Parent %d 0 R /SE %d 0 R /Dest [%d 0 R /XYZ %s %.2F null]',
                bin2hex($label), $parent, $structureId, $heading['page'],
                $heading['left'] === 0.0 ? '0' : sprintf('%.2F', $heading['left']), $heading['top'],
            );
            if (isset($last[$parent])) {
                $previous = $last[$parent];
                $objects[$previous] .= " /Next {$id} 0 R";
                $objects[$id] .= " /Prev {$previous} 0 R";
            }
            $first[$parent] ??= $id;
            $last[$parent] = $id;

            // With all bookmarks open by default, each parent's count
            // includes all its descendants.
            foreach ($parents as $ancestor) {
                $counts[$ancestor] = ($counts[$ancestor] ?? 0) + 1;
            }
            $parents[$level] = $id;
        }

        $end = count($objects);
        for ($id = $root; $id <= $end; ++$id) {
            if (isset($first[$id])) {
                $objects[$id] .= " /First {$first[$id]} 0 R /Last {$last[$id]} 0 R /Count {$counts[$id]}";
            }
            $objects[$id] .= ' >>';
        }

        return " /Outlines {$root} 0 R";
    }
}
