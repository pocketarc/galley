<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\CounterValue;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Html\Bookmark;
use PocketArc\Galley\Layout\InlineText;
use PocketArc\Galley\Layout\TextLine;

final class PdfOutline
{
    private array $entries = [];
    private array $counters = [];
    private int $leadingSpaces = 0;
    private ?int $leadingStructure = null;
    private int $leadingLine = 0;

    public function __construct(private readonly ?string $language = null) {}

    public function add(
        int $structureId, Bookmark $bookmark, int $pageId, int $pageIndex, float $left, float $top, TextLine $line,
    ): void {
        if ($this->leadingStructure !== $structureId || $this->leadingLine !== $line->sourceLine) {
            $this->leadingSpaces = 0;
        }
        $leading = $line->label !== null && ($this->entries[$structureId]['label'] ?? '') === ''
            && trim($line->label->text, " \t".InlineText::NO_BREAK_SPACE) === '';
        if ($leading) {
            $this->leadingSpaces += strlen($line->label->text);
            $this->leadingStructure = $structureId;
            $this->leadingLine = $line->sourceLine;
        }
        if (!isset($this->entries[$structureId])) {
            if (trim($line->text) === '') {
                return;
            }
            $parts = $bookmark->labelParts();
            // A full snapshot could keep a copy of every custom counter on every sheet.
            foreach ($parts as $part) {
                if ($part instanceof CounterReference) {
                    $this->counters[$pageIndex][$part->name] = 0;
                }
            }
            $this->entries[$structureId] = [
                'level' => $bookmark->level,
                'open' => $bookmark->open,
                'page' => $pageId,
                'index' => $pageIndex,
                'left' => $left,
                'top' => $top,
                'parts' => $parts,
                'needsText' => in_array(TextSource::Text, $parts, true),
                'initial' => in_array(TextSource::FirstLetter, $parts, true) ? $line->firstLetter($this->language) : '',
                'label' => '',
                'space' => false,
                'line' => $line->sourceLine,
                'paragraph' => $line->paragraph,
            ];
        }
        $entry = &$this->entries[$structureId];
        if (!$entry['needsText'] || $leading || $line->label?->text === ''
            || strlen($entry['label']) > PdfWriter::MAX_STRING_BYTES) {
            return;
        }

        // A line break adds a space to the bookmark label only if it's
        // explicit or falls between words.
        if ($entry['label'] !== '' && ($entry['space'] || $entry['line'] !== $line->sourceLine
            || $entry['paragraph'] !== $line->paragraph)) {
            $entry['label'] .= ' ';
        }
        if ($this->leadingSpaces > 0) {
            $entry['label'] .= str_repeat(' ', min($this->leadingSpaces, PdfWriter::MAX_STRING_BYTES));
            $this->leadingSpaces = 0;
        }
        $entry['space'] = $line->label === null && $line->spaceAfter;
        $entry['line'] = $line->sourceLine;
        $entry['paragraph'] = $line->paragraph;

        // One byte past the label limit is enough to detect overflow
        // without storing the rest of the text.
        $remaining = PdfWriter::MAX_STRING_BYTES + 1 - strlen($entry['label']);
        $entry['label'] .= $line->label === null ? substr($line->original ?? $line->text, 0, $remaining)
            : strtr(substr($line->label->text, 0, $remaining), "\t".InlineText::NO_BREAK_SPACE, '  ');
    }

    public function captureCounters(int $pageIndex, array $counters): void
    {
        foreach ($this->counters[$pageIndex] ?? [] as $name => $_) {
            $this->counters[$pageIndex][$name] = $counters[$name] ?? 0;
        }
    }

    public function useDefaultCounters(int $pages): void
    {
        foreach (array_keys($this->counters) as $index) {
            $this->captureCounters($index, ['page' => $index + 1, 'pages' => $pages]);
        }
    }

    private function labelFragments(array $entry): iterable
    {
        foreach ($entry['parts'] as $part) {
            if ($part instanceof CounterValue) {
                foreach ($part->fragments() as $fragment) {
                    yield GeneratedText::normalize($fragment, named: false);
                }
                continue;
            }
            yield match (true) {
                $part === TextSource::Text => $entry['label'],
                $part === TextSource::FirstLetter => $entry['initial'],
                $part instanceof CounterReference => GeneratedText::normalize(
                    $part->raw($this->counters[$entry['index']]), named: false
                ),
                default => $part,
            };
        }
    }

    public function write(array &$objects): string
    {
        if ($this->entries === []) {
            return '';
        }

        $root = count($objects) + 1;
        $objects[$root] = '<< /Type /Outlines';
        $parents = [0 => $root];
        $first = $last = $parentOf = $open = [];
        foreach ($this->entries as $structureId => $entry) {
            // Bookmark levels can skip numbers, so the parent is the
            // nearest preceding bookmark with a smaller level number.
            $level = $entry['level'];
            while (count($parents) > 1 && array_key_last($parents) >= $level) {
                array_pop($parents);
            }
            $parent = $parents[array_key_last($parents)];
            $id = count($objects) + 1;
            $parentOf[$id] = $parent;
            $open[$id] = $entry['open'];
            // The PDF string length limit applies to the entire label after content() expansion.
            $label = '';
            foreach ($this->labelFragments($entry) as $text) {
                $remaining = PdfWriter::MAX_STRING_BYTES + 1 - strlen($label);
                $label .= substr($text, 0, $remaining);
                if (strlen($label) > PdfWriter::MAX_STRING_BYTES) {
                    break;
                }
            }
            if (strlen($label) > PdfWriter::MAX_STRING_BYTES) {
                $label = substr($label, 0, PdfWriter::MAX_STRING_BYTES - 3).'...';
            }
            $objects[$id] = sprintf(
                '<< /Title <%s> /Parent %d 0 R /SE %d 0 R /Dest [%d 0 R /XYZ %s %.2F null]',
                bin2hex($label), $parent, $structureId, $entry['page'],
                $entry['left'] === 0.0 ? '0' : sprintf('%.2F', $entry['left']), $entry['top'],
            );
            if (isset($last[$parent])) {
                $previous = $last[$parent];
                $objects[$previous] .= " /Next {$id} 0 R";
                $objects[$id] .= " /Prev {$previous} 0 R";
            }
            $first[$parent] ??= $id;
            $last[$parent] = $id;
            $parents[$level] = $id;
        }

        // A closed bookmark records how many descendants it would reveal
        // if opened but adds only one to its parent's count.
        $counts = [];
        for ($id = count($objects); $id >= $root; --$id) {
            $count = $counts[$id] ?? 0;
            if ($id !== $root) {
                $parent = $parentOf[$id];
                $count = $open[$id] ? $count : -$count;
                $counts[$parent] = ($counts[$parent] ?? 0) + 1 + max(0, $count);
            }
            if (isset($first[$id])) {
                $objects[$id] .= " /First {$first[$id]} 0 R /Last {$last[$id]} 0 R /Count {$count}";
            }
            $objects[$id] .= ' >>';
        }

        return " /Outlines {$root} 0 R";
    }
}
