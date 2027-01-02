<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Layout\TitleRange;

final class ElementStrings
{
    public readonly bool $needsText;
    public readonly bool $needsInitial;
    public int $order;
    public ?string $language;
    private InlineContent $content;
    private int $start;
    private ?int $end = null;
    private int $initialStart;
    private ?int $initialEnd;
    private int $firstRun;

    public static function end(): self
    {
        static $end = new self([]);

        return $end;
    }

    public function __construct(public readonly array $assignments)
    {
        $this->needsText = array_any($assignments, static fn (array $set) => in_array(TextSource::Text, $set[1], true));
        $this->needsInitial = array_any($assignments, static fn (array $set) => in_array(TextSource::FirstLetter, $set[1], true));
    }

    public function bind(
        InlineContent $content, int $start, int $initialStart, int $firstRun, ?int $end = null, ?int $initialEnd = null,
    ): void {
        $this->content = $content;
        $this->start = $start;
        $this->end = $end;
        $this->initialStart = $initialStart;
        $this->initialEnd = $initialEnd;
        $this->firstRun = $firstRun;
    }

    public function isComplete(): bool
    {
        return $this->end !== null;
    }

    public function range(): TitleRange
    {
        return $this->content->range($this->start, $this->end);
    }

    public function initial(): string
    {
        return $this->content->initial($this->initialStart, $this->initialEnd, $this->firstRun, $this->language);
    }
}
