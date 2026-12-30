<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Dom\Element;
use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\HiddenStrings;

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
    private ?string $initial = null;
    private bool $space = false;

    public function __construct(private readonly Flow $flow)
    {
        foreach ($flow->metadataStrings() as $strings) {
            $this->collectHidden(0, true, $strings);
        }
    }

    public function collectHidden(int $page, bool $first, HiddenStrings $strings): bool
    {
        $value = $strings->resolve();
        if ($value === null) {
            return false;
        }
        $this->finish();
        $this->record($page, $first, ...$value);

        return true;
    }

    public function collect(int $page, bool $first, TextLine $line): void
    {
        // Restarting layout at a different sheet width can give fragments of the same element distinct block objects.
        if ($line->stringSource !== $this->source) {
            $this->finish();
            $this->source = $line->stringSource;
            $this->page = $page;
            $this->first = $first;
            $this->assignments = $this->flow->stringAssignments($this->source);
            foreach ($this->assignments as [, $parts]) {
                if (in_array(TextSource::Text, $parts, true)) {
                    $this->text = '';
                }
                if (in_array(TextSource::FirstLetter, $parts, true)) {
                    $this->initial ??= MarginContent::collapseWhitespace(
                        $line->firstLetter($this->flow->language, named: true)
                    );
                }
            }
            $this->space = false;
        }

        if ($this->text !== null) {
            if ($this->space) {
                $this->text .= ' ';
            }
            $this->text .= $line->stringValue();
            $this->space = $line->spaceAfter;
        }
    }

    private function finish(): void
    {
        if ($this->assignments === []) {
            return;
        }
        $text = MarginContent::collapseWhitespace($this->text ?? '');
        $this->record($this->page, $this->first, $this->assignments, $text, $this->initial);
        $this->assignments = [];
        $this->text = null;
        $this->initial = null;
    }

    private function record(int $page, bool $atStart, array $assignments, string $text, ?string $initial): void
    {
        foreach ($assignments as [$name, $parts]) {
            $value = [$parts, $text, $initial];
            $this->pages[$page][$name] ??= ['first' => $value, 'atStart' => $atStart];
            $this->pages[$page][$name]['last'] = $value;
        }
    }

    private static function capture(array $value, array $counters): array
    {
        [$parts, $text, $initial] = $value;
        foreach ($parts as $key => $part) {
            if ($part === TextSource::FirstLetter) {
                $parts[$key] = $initial;
            } elseif ($part instanceof CounterReference) {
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
                yield $part === TextSource::Text ? $text : $part;
            }
        }
    }
}
