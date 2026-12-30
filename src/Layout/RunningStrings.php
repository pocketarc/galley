<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Dom\Element;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Html\Flow;

final class RunningStrings
{
    private array $pages = [];
    private array $current = [];
    private array $last = [];
    private ?Element $source = null;
    private array $assignments = [];
    private int $page;
    private bool $first;
    private ?string $text = null;
    private bool $space = false;

    public function __construct(private readonly Flow $flow) {}

    public function collect(int $page, bool $first, TextLine $line): void
    {
        // Restarting layout at a different sheet width can give fragments of the same element distinct block objects.
        if ($line->stringSource !== $this->source) {
            $this->finish();
            $this->source = $line->stringSource;
            $this->page = $page;
            $this->first = $first;
            $this->assignments = $this->flow->stringAssignments($this->source);
            $this->text = array_any($this->assignments, static fn (array $entry) => in_array(null, $entry[1], true))
                ? '' : null;
            $this->space = false;
        }

        if ($this->text !== null) {
            if ($this->space) {
                $this->text .= ' ';
            }
            $this->text .= $line->stringText ?? $line->original ?? $line->text;
            $this->space = $line->spaceAfter;
        }
    }

    private function finish(): void
    {
        if ($this->assignments === []) {
            return;
        }
        $text = MarginContent::collapseWhitespace($this->text ?? '');
        foreach ($this->assignments as [$name, $parts]) {
            $value = [$parts, $text];
            $this->pages[$this->page][$name] ??= ['first' => $value, 'atStart' => $this->first];
            $this->pages[$this->page][$name]['last'] = $value;
        }
        $this->assignments = [];
        $this->text = null;
    }

    public function advance(int $page): void
    {
        $this->finish();
        $this->current = [];
        foreach ($this->pages[$page] ?? [] as $name => $entry) {
            $this->current[$name] = [
                'first' => $entry['first'],
                'start' => $entry['atStart'] ? $entry['first'] : ($this->last[$name] ?? []),
                'first-except' => [],
            ];
            $this->last[$name] = $entry['last'];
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
