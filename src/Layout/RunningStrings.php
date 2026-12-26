<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Html\HiddenStrings;

final class RunningStrings
{
    private array $pages = [];
    private array $texts = [];
    private array $current = [];
    private array $last = [];

    public function collect(int $page, bool $first, TextLine|HiddenStrings $item, string $language): void
    {
        if ($item instanceof HiddenStrings) {
            $this->pages[$page][] = [null, $first, $item->assignments, $item->initial, $item->text];
            return;
        }
        $id = $item->paragraph;
        if (!isset($this->texts[$id])) {
            $initial = null;
            $this->texts[$id] = [];
            foreach ($item->strings as [, $parts]) {
                if (in_array(TextSource::Text, $parts, true)) {
                    $this->texts[$id] = ['text' => '', 'space' => false];
                }
                if (in_array(TextSource::FirstLetter, $parts, true)) {
                    $initial ??= MarginContent::collapse($item->firstLetter($language));
                }
            }
            $this->pages[$page][] = [$id, $first, $item->strings, $initial, null];
        }

        // A running title must include the full heading even when it spans several pages.
        $entry = &$this->texts[$id];
        if ($entry === []) {
            return;
        }
        if ($entry['space']) {
            $entry['text'] .= ' ';
        }
        $entry['text'] .= $item->original ?? $item->text;
        $entry['space'] = $item->spaceAfter;
    }

    public function advance(int $page, int $pages, array $counters, iterable $metadata = []): void
    {
        $this->current = [];
        // Named strings from <head> take effect before the first line of body text on the first sheet.
        foreach ($metadata as $item) {
            $this->assign($item->assignments, $item->text, $item->initial, true, $pages, $counters);
        }
        foreach ($this->pages[$page] ?? [] as [$id, $first, $assignments, $initial, $text]) {
            if ($id !== null) {
                $text = MarginContent::collapse($this->texts[$id]['text'] ?? '');
                unset($this->texts[$id]);
            }
            $this->assign($assignments, $text, $initial, $first, $pages, $counters);
        }
        unset($this->pages[$page]);
    }

    private function assign(
        array $assignments, string $text, ?string $initial, bool $first, int $pages, array $counters,
    ): void {
        foreach ($assignments as [$name, $parts]) {
            // A named string keeps the counter value from the sheet where the element starts.
            foreach ($parts as $key => $part) {
                if ($part === TextSource::FirstLetter) {
                    $parts[$key] = $initial;
                } elseif ($part instanceof CounterReference) {
                    $parts[$key] = MarginContent::collapse($part->format($counters['page'], $pages, $counters));
                }
            }
            $value = [$parts, $text];
            // `start` keeps the previous value unless the first element on the page sets the string.
            $this->current[$name] ??= [
                'first' => $value,
                'start' => $first ? $value : ($this->last[$name] ?? []),
                'first-except' => [],
            ];
            $this->last[$name] = $value;
        }
    }

    public function fragments(string $name, string $position): iterable
    {
        $value = $this->current[$name][$position] ?? $this->last[$name] ?? [];
        if ($value !== []) {
            [$parts, $text] = $value;
            foreach ($parts as $part) {
                yield $part === TextSource::Text ? $text : $part;
            }
        }
    }
}
