<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\MarginContent;

final readonly class TitleRange
{
    public function __construct(
        public string $buffer,
        public int $start,
        public int $end,
        public bool $inline,
    ) {}

    public function text(): string
    {
        $text = substr($this->buffer, $this->start, $this->end - $this->start);

        return $this->inline ? trim(MarginContent::collapseWhitespace($text), ' ')
            : MarginContent::collapseWhitespace(trim($text, "\r"));
    }
}
