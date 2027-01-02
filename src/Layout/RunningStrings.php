<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\CounterValue;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\HiddenStrings;
use PocketArc\Galley\PdfWriter;
use WeakMap;

final class RunningStrings
{
    private array $pages = [];
    private array $current = [];
    private array $last = [];
    private array $pendingNames = [];
    private bool $started = false;
    private ?WeakMap $openingText = null;
    private array $blocks = [];
    private int $textDepth = 0;
    private string $text = '';
    private ?int $paragraph = null;
    private bool $space = false;

    public function __construct(private readonly Flow $flow)
    {
        foreach ($flow->metadataStrings() as $strings) {
            $this->collectHidden(0, true, $strings);
        }
    }

    public function collectOpening(int $page, iterable $items): void
    {
        // A title that starts on the first sheet can include text from later sheets.
        if ($page === 0 || $this->blocks !== []) {
            iterator_count($this->collect($page, $items));
            if ($page > 0) {
                unset($this->pages[$page]);
            }
        }
    }

    public function collectInterrupted(int $page, array $rows): void
    {
        // Trial layout of the second sheet can fail before the paginator yields the first.
        if ($rows === [] || ($page === 0 && $rows[0]->afterCover)) {
            return;
        }
        if ($page < PdfWriter::MAX_PAGES && ($page === 0 || $this->blocks !== [])) {
            $this->collectOpening($page, Paginator::place($rows, $rows[0]->paper));
        }
    }

    public function openingValues(array $knownCounters, int $completedPages): self
    {
        // The same running title can appear under different page names with different page counters.
        $this->openingText ??= new WeakMap();
        $copy = clone $this;
        $copy->advance(0, $knownCounters, deferMissing: true);
        if ($completedPages === 0) {
            foreach ($this->flow->bodyStringCounts() as $name => $count) {
                $remaining = $count - ($this->pages[0][$name]['assigned'] ?? 0);
                if ($remaining > 0) {
                    $copy->pendingNames[$name] = $remaining;
                    unset($copy->last[$name]);
                }
            }
        }

        return $copy;
    }

    public function openingAssignments(int $completedPages, Closure $capture): array
    {
        $copy = $this->openingValues([], $completedPages);
        $assignments = [];
        foreach ($copy->current + $copy->pendingNames as $name => $_) {
            $first = $copy->current[$name]['first'] ?? [];
            $key = $capture($copy->fragments($name, 'first', ranges: true));
            $assignments[$name.' first'] = $key;
            $assignments[$name.' start'] = $first !== [] && ($copy->current[$name]['start'] ?? []) === $first
                ? $key : $capture($copy->fragments($name, 'start', ranges: true));
            $sameLast = $first === []
                ? ($copy->pendingNames[$name] ?? 0) === 1
                : ($copy->last[$name] ?? []) === $first;
            $assignments[$name.' last'] = $sameLast
                ? $key : $capture($copy->fragments($name, 'last', ranges: true));
        }

        return $assignments;
    }

    public function collect(int $page, iterable $items): iterable
    {
        $first = true;
        foreach ($items as $item) {
            if ($item instanceof BlockStrings) {
                $this->collectBlock($page, $first, $item);
            } elseif ($item instanceof ElementStrings) {
                $this->collectInline($page, $first, $item);
            } elseif ($item instanceof HiddenStrings) {
                if ($this->collectHidden($page, $first, $item)) {
                    $first = false;
                }
            } else {
                if ($item instanceof TextLine) {
                    $this->append($item);
                    $first = false;
                }
                yield $item;
            }
        }
        if ($page === 0 && !$first) {
            $this->started = true;
        }
    }

    public function collectInline(int $page, bool $first, ElementStrings $source): void
    {
        $this->record($page, $first, $source->order, $source->assignments, $source, null);
    }

    public function collectHidden(int $page, bool $first, HiddenStrings $strings): bool
    {
        $value = $strings->resolve();
        if ($value === null) {
            return false;
        }
        $this->record($page, $first, $strings->order, ...$value);

        return true;
    }

    public function collectBlock(int $page, bool $first, BlockStrings $block): void
    {
        if ($block->source === null) {
            $closed = array_pop($this->blocks);
            $closed->end = strlen($this->text);
            if ($closed->needsText) {
                --$this->textDepth;
            }
            return;
        }

        $assignments = $this->flow->stringAssignments($block->source);
        $block->bind($assignments);
        if ($block->needsText) {
            ++$this->textDepth;
        }
        $this->blocks[] = $block;
        $this->record($page, $first, $block->order, $assignments, $block, null);
    }

    public function append(TextLine $line): void
    {
        if ($this->blocks === []) {
            return;
        }
        // The space between paragraphs belongs to the outer title. The next paragraph's title starts after it.
        $collect = $this->textDepth > 0 && ($line->label?->text !== '' || $line->label->endsLine);
        if ($collect) {
            if ($this->paragraph !== null && $this->paragraph !== $line->paragraph) {
                $this->text .= "\r";
            } elseif ($this->space) {
                $this->text .= ' ';
            }
        }
        $initial = null;
        for ($i = count($this->blocks) - 1; $i >= 0; --$i) {
            $block = $this->blocks[$i];
            if ($block->start !== null) {
                break;
            }
            $block->start = strlen($this->text);
            if ($block->needsInitial) {
                $block->initial = $initial ??= MarginContent::collapseWhitespace(
                    $line->firstLetter($this->flow->language, named: true)
                );
            }
        }
        if ($collect) {
            $this->text .= $line->label === null ? $line->stringValue()
                : str_replace(InlineText::NO_BREAK_SPACE, "\u{00a0}", $line->label->text);
            $this->paragraph = $line->paragraph;
            $this->space = $line->label->spaceAfter ?? $line->spaceAfter;
        }
    }

    private function record(
        int $page,
        bool $atStart,
        int $order,
        array $assignments,
        string|BlockStrings|ElementStrings $text,
        ?string $initial,
    ): void {
        foreach ($assignments as [$name, $parts]) {
            $value = [$parts, $text, $initial];
            $entry = &$this->pages[$page][$name];
            if ($page === 0 && $order > 0) {
                $entry['assigned'] = ($entry['assigned'] ?? 0) + 1;
            }
            if (!isset($entry['firstOrder']) || $order < $entry['firstOrder']) {
                $entry['first'] = $value;
                $entry['firstOrder'] = $order;
                $entry['atStart'] = $atStart;
            }
            if (!isset($entry['lastOrder']) || $order >= $entry['lastOrder']) {
                $entry['last'] = $value;
                $entry['lastOrder'] = $order;
            }
        }
    }

    private static function capture(array $value, array $counters, bool $deferMissing): array
    {
        [$source, $text, $initial] = $value;
        $parts = [];
        $known = true;
        foreach ($source as $part) {
            if ($part instanceof CounterReference) {
                if ($deferMissing && !isset($counters[$part->name])) {
                    $known = false;
                    $parts[] = $part;
                } else {
                    $parts[] = $part->format($counters);
                }
                continue;
            }
            if ($part === TextSource::FirstLetter) {
                $parts[] = match (true) {
                    $text instanceof BlockStrings => $text->initial,
                    $text instanceof ElementStrings => $text->initial(),
                    default => $initial,
                };
            } else {
                $parts[] = $part;
            }
            if ($part instanceof TextSource && (($text instanceof ElementStrings && !$text->isComplete())
                || ($text instanceof BlockStrings && !$text->isComplete($part)))) {
                $known = false;
                $parts[] = ['pending' => $text->order.':'.$part->value];
            }
        }

        return [$parts, $text, $known];
    }

    public function advance(int $page, array $counters, bool $deferMissing = false): void
    {
        $this->current = [];
        foreach ($this->pages[$page] ?? [] as $name => $entry) {
            // A title takes its counter values from the sheet where its block starts.
            $first = self::capture($entry['first'], $counters, $deferMissing);
            $this->current[$name] = [
                'first' => $first,
                'start' => $entry['atStart'] ? $first : ($this->last[$name] ?? []),
                'first-except' => [],
            ];
            $this->last[$name] = $entry['last'] === $entry['first'] ? $first : self::capture($entry['last'], $counters, $deferMissing);
        }
        unset($this->pages[$page]);
    }

    public function known(string $name, string $position): bool
    {
        $value = $this->current[$name][$position] ?? $this->last[$name] ?? [];

        // Titles assigned after the first line do not count toward the sheet's starting title.
        return $value[2] ?? ($position === 'first-except' || ($position === 'start' && $this->started)
            || !isset($this->pendingNames[$name]));
    }

    public function fragments(string $name, string $position, bool $ranges = false): iterable
    {
        $value = $this->current[$name][$position] ?? $this->last[$name] ?? [];
        if ($value === [] && !$this->known($name, $position)) {
            yield null;
        } elseif ($value !== []) {
            [$parts, $text] = $value;
            foreach ($parts as $part) {
                if (is_array($part)) {
                    yield $ranges ? $part : null;
                    continue;
                }
                if ($part instanceof CounterValue) {
                    foreach ($part->fragments() as $fragment) {
                        yield MarginContent::collapseWhitespace($fragment);
                    }
                    continue;
                }
                if ($part === TextSource::Text && !is_string($text)) {
                    $source = $text;
                    // Nested titles can overlap in the buffer, and copying each title separately can duplicate the same text many times.
                    if ($ranges) {
                        yield $source instanceof BlockStrings ? $source->range($this->text) : $source->range();
                        continue;
                    }
                    $text = $this->openingText[$source] ?? ($source instanceof BlockStrings
                        ? $source->range($this->text) : $source->range())->text();
                    if ($this->openingText !== null) {
                        $this->openingText[$source] = $text;
                    }
                }
                yield $part === TextSource::Text ? $text : $part;
            }
        }
    }
}
