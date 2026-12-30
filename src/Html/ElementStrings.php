<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\TextSource;

final class ElementStrings
{
    public readonly bool $needsText;
    public readonly bool $needsInitial;
    public int $order;
    public ?string $language;
    private InlineContent $content;
    private int $start;
    private int $end;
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

    public function finish(InlineContent $content, int $start, int $end, int $firstRun): void
    {
        $this->content = $content;
        $this->start = $start;
        $this->end = $end;
        $this->firstRun = $firstRun;
    }

    public function text(): string
    {
        return $this->content->text($this->start, $this->end);
    }

    public function initial(): string
    {
        return $this->content->initial($this->start, $this->end, $this->firstRun, $this->language);
    }
}
