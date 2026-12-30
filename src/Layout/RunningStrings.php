<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Dom\Element;
use PocketArc\Galley\Css\CounterReference;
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

    private static function capture(array $value, array $counters): array
    {
        [$parts, $text] = $value;
        foreach ($parts as $key => $part) {
            if ($part instanceof CounterReference) {
                $parts[$key] = $part->format($counters);
            }
        }

        return [$parts, $text];
    }

    public function advance(int $page, array $counters): void
    {
        $this->finish();
        $this->current = [];
        foreach ($this->pages[$page] ?? [] as $name => $entry) {
            // A running title takes its counter values from the sheet where its heading or paragraph starts.
            $first = self::capture($entry['first'], $counters);
            $this->current[$name] = [
                'first' => $first,
                'start' => $entry['atStart'] ? $first : ($this->last[$name] ?? []),
                'first-except' => [],
            ];
            $this->last[$name] = $entry['last'] === $entry['first'] ? $first : self::capture($entry['last'], $counters);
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
