<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class InlineText
{
    private function __construct(
        public string $text,
        private ?string $original,
        public array $breaks,
        public int $start = 0,
    ) {}

    public static function collapse(string $text, ?string $original, array $opportunities): self
    {
        $collapsed = '';
        $breaks = [];
        $start = 0;
        foreach ($opportunities as $end => $_) {
            if ($end === 0 || $end === strlen($text) || $text[$end - 1] <= ' ' || $text[$end] <= ' ') {
                continue;
            }
            $part = preg_replace('/\s+/', ' ', substr($text, $start, $end - $start));
            $collapsed .= $start === 0 ? ltrim($part) : $part;
            $breaks[strlen($collapsed)] = true;
            $start = $end;
        }
        $collapsed .= preg_replace('/\s+/', ' ', substr($text, $start));
        if ($original !== null) {
            $original = trim(preg_replace('/\s+/', ' ', $original));
        }

        return new self(trim($collapsed), $original, $breaks);
    }

    public function slice(int $offset): self
    {
        $remaining = [];
        foreach ($this->breaks as $at => $_) {
            if ($at > $offset) {
                $remaining[$at - $offset] = true;
            }
        }

        return new self(substr($this->text, $offset), $this->original, $remaining, $this->start + $offset);
    }

    public function originalFor(int $offset, string $line): ?string
    {
        if ($this->original === null) {
            return null;
        }
        $source = substr($this->original, $this->start + $offset, strlen($line));

        return $source === $line ? null : $source;
    }
}
