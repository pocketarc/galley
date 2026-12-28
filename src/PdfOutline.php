<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\CounterValue;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Html\Bookmark;
use PocketArc\Galley\Layout\TextLine;

final class PdfOutline
{
    private array $entries = [];
    private array $pending = [];

    public function add(
        int $structureId, Bookmark $bookmark, int $pageId, float $left, float $top, TextLine $line, string $initial,
    ): void {
        // Bookmarks target the first line of visible text, even when the heading starts on an earlier page.
        if (!isset($this->entries[$structureId])
            && array_any($bookmark->label, static fn ($part) => $part instanceof CounterReference)) {
            $this->pending[$pageId][] = $structureId;
        }
        $this->entries[$structureId] ??= [
            'level' => $bookmark->level,
            'open' => $bookmark->open,
            'page' => $pageId,
            'left' => $left,
            'top' => $top,
            'parts' => $bookmark->label,
            'initial' => $initial,
            'label' => '',
            'space' => false,
            'paragraph' => $line->paragraph,
        ];
        $entry = &$this->entries[$structureId];
        if (!$bookmark->needsText || strlen($entry['label']) > PdfWriter::MAX_STRING_BYTES) {
            return;
        }

        // Block boundaries separate words in bookmark labels even when the HTML has no space.
        if ($entry['space'] || $entry['paragraph'] !== $line->paragraph) {
            $entry['label'] .= ' ';
        }
        $entry['space'] = $line->spaceAfter;
        $entry['paragraph'] = $line->paragraph;

        // One byte past the label limit is enough to detect overflow
        // without storing the rest of the text.
        $remaining = PdfWriter::MAX_STRING_BYTES + 1 - strlen($entry['label']);
        $entry['label'] .= substr($line->sourceBytes(), 0, $remaining);
    }

    public function resolveCounters(int $pageId, int $pages, array $counters): void
    {
        foreach ($this->pending[$pageId] ?? [] as $id) {
            foreach ($this->entries[$id]['parts'] as $key => $part) {
                if ($part instanceof CounterReference) {
                    $text = $part->format($counters['page'], $pages, $counters);
                    $this->entries[$id]['parts'][$key] = GeneratedText::bookmarkText($text);
                }
            }
        }
        unset($this->pending[$pageId]);
    }

    private static function labelFragments(array $entry): iterable
    {
        foreach ($entry['parts'] as $part) {
            if ($part instanceof CounterValue) {
                foreach ($part->fragments() as $fragment) {
                    yield GeneratedText::bookmarkText($fragment);
                }
            } else {
                yield match ($part) {
                    TextSource::Text => $source ??= WinAnsi::decode($entry['label']),
                    TextSource::FirstLetter => $entry['initial'],
                    default => $part,
                };
            }
        }
    }

    private static function labelHex(array $entry): string
    {
        $label = '';
        foreach (self::labelFragments($entry) as $text) {
            $remaining = PdfWriter::MAX_STRING_BYTES - strlen($label);
            $unicode = preg_match(WinAnsi::NONPRINTING, $text, $match, PREG_OFFSET_CAPTURE);
            $prefix = WinAnsi::pdfText(substr($text, 0, min($match[0][1] ?? strlen($text), 3 * ($remaining + 1))));
            if ($unicode !== 0 && strlen($prefix) < $remaining) {
                // Each PDF text string uses one encoding for the whole label, even when only one part contains Unicode.
                return PdfWriter::unicodeBookmark(self::labelFragments($entry));
            }
            if ($unicode !== 0 || strlen($prefix) > $remaining) {
                $label = substr($label.$prefix, 0, PdfWriter::MAX_STRING_BYTES - 3).'...';
                break;
            }
            $label .= $prefix;
        }

        return WinAnsi::labelHex($label);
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
            $objects[$id] = sprintf(
                '<< /Title <%s> /Parent %d 0 R /SE %d 0 R /Dest [%d 0 R /XYZ %s %.2F null]',
                self::labelHex($entry), $parent, $structureId, $entry['page'],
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
