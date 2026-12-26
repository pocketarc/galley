<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextSource;

final class RunningStrings
{
    private array $pages = [];
    private array $texts = [];
    private array $current = [];
    private array $last = [];

    public function collect(int $page, bool $first, array $lines, string $language): void
    {
        $id = $lines[0]->paragraph;
        if (!isset($this->texts[$id])) {
            $initial = null;
            $this->texts[$id] = [];
            foreach ($lines[0]->strings as [, $parts]) {
                if (in_array(TextSource::Text, $parts, true)) {
                    $this->texts[$id] = ['text' => '', 'space' => false];
                }
                if (in_array(TextSource::FirstLetter, $parts, true)) {
                    $initial ??= MarginContent::collapse($lines[0]->firstLetter($language));
                }
            }
            $this->pages[$page][] = [$id, $first, $lines[0]->strings, $initial];
        }

        // A running title must include the full heading even when it spans several pages.
        $entry = &$this->texts[$id];
        if ($entry === []) {
            return;
        }
        foreach ($lines as $line) {
            if ($entry['space']) {
                $entry['text'] .= ' ';
            }
            $entry['text'] .= $line->original ?? $line->text;
            $entry['space'] = $line->spaceAfter;
        }
    }

    public function advance(int $page, int $pages, array $counters, iterable $metadata = []): void
    {
        $this->current = [];
        // Named strings from <head> take effect before the first line of body text on the first sheet.
        foreach ($metadata as [$assignments, $text, $initial]) {
            $this->assign($assignments, $text, $initial, true, $pages, $counters);
        }
        foreach ($this->pages[$page] ?? [] as [$id, $first, $assignments, $initial]) {
            $text = MarginContent::collapse($this->texts[$id]['text'] ?? '');
            $this->assign($assignments, $text, $initial, $first, $pages, $counters);
            unset($this->texts[$id]);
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
