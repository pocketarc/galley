<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Dom\Element;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextSource;

final class BlockStrings
{
    public private(set) bool $needsText;
    public private(set) bool $needsInitial;
    public ?int $start = null;
    public ?int $end = null;
    public string $initial = '';

    public function __construct(public readonly ?Element $source, public readonly int $order) {}

    public static function end(): self
    {
        return new self(null, 0);
    }

    public function bind(array $assignments): void
    {
        $this->needsText = array_any($assignments, static fn (array $set) => in_array(TextSource::Text, $set[1], true));
        $this->needsInitial = array_any($assignments, static fn (array $set) => in_array(TextSource::FirstLetter, $set[1], true));
    }

    public function isComplete(TextSource $part): bool
    {
        return $this->end !== null || ($part === TextSource::FirstLetter && $this->start !== null);
    }

    public function text(string $buffer): string
    {
        if ($this->start === null || $this->end === null) {
            return '';
        }

        $text = substr($buffer, $this->start, $this->end - $this->start);

        return MarginContent::collapseWhitespace(trim($text, "\r"));
    }
}
