<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\MarginContent;

final class RunningStrings
{
    private array $pages = [];
    private array $texts = [];
    private array $current = [];
    private array $last = [];

    public function collect(int $page, bool $first, array $lines): void
    {
        $id = $lines[0]->paragraph;
        if (!isset($this->texts[$id])) {
            $this->pages[$page][] = [$id, $first, $lines[0]->strings];
            $this->texts[$id] = [];
            foreach ($lines[0]->strings as [, $parts]) {
                if (in_array(null, $parts, true)) {
                    $this->texts[$id] = ['text' => '', 'space' => false];
                    break;
                }
            }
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

    public function advance(int $page, int $pages, array $counters): void
    {
        $this->current = [];
        foreach ($this->pages[$page] ?? [] as [$id, $first, $assignments]) {
            $text = MarginContent::collapse($this->texts[$id]['text'] ?? '');
            foreach ($assignments as [$name, $parts]) {
                // A named string keeps the counter value from the sheet where the element starts.
                foreach ($parts as $key => $part) {
                    if ($part instanceof CounterReference) {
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
            unset($this->texts[$id]);
        }
        unset($this->pages[$page]);
    }

    public function fragments(string $name, string $position): iterable
    {
        $value = $this->current[$name][$position] ?? $this->last[$name] ?? [];
        if ($value !== []) {
            [$parts, $text] = $value;
            foreach ($parts as $part) {
                yield $part ?? $text;
            }
        }
    }
}
