<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\CounterValue;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Html\ElementStrings;

final class RunningStrings
{
    private array $pages = [];
    private array $blocks = [];
    private array $current = [];
    private array $last = [];

    public function collect(int $page, bool $first, ElementStrings|BlockStrings $item): void
    {
        if ($item instanceof BlockStrings) {
            $this->blocks[$item->id] = $item;
        }
        $this->pages[$page][] = [$item, $first];
    }

    public function append(TextLine $line, string $language): void
    {
        // A running title can include text from several paragraphs across multiple pages.
        foreach ($line->stringBlocks as $id) {
            $this->blocks[$id]->append($line, $language);
        }
    }

    public function advance(int $page, int $pages, array $counters, iterable $metadata = []): void
    {
        $this->current = [];
        // Named strings from <head> take effect before the first line of body text on the first sheet.
        foreach ($metadata as $item) {
            $this->assign($item->assignments, $item->text, $item->initial, true, $pages, $counters);
        }
        foreach ($this->pages[$page] ?? [] as [$item, $first]) {
            if ($item instanceof BlockStrings) {
                unset($this->blocks[$item->id]);
            }
            $this->assign($item->assignments, MarginContent::collapse($item->text), $item->initial, $first, $pages, $counters);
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
                if ($part instanceof CounterValue) {
                    foreach ($part->fragments() as $fragment) {
                        yield MarginContent::collapse($fragment);
                    }
                } else {
                    yield $part === TextSource::Text ? $text : $part;
                }
            }
        }
    }
}
