<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Html\TextRun;

final class InlineText
{
    public private(set) string $text = '';
    public private(set) ?string $original = null;
    private array $breaks = [];
    private bool $pendingBreak = false;
    private array $colors = [];
    private string $activeColor;

    public function __construct(private readonly string $baseColor, private readonly ?string $language)
    {
        $this->activeColor = $baseColor;
    }

    public function opportunity(): void
    {
        $this->pendingBreak = $this->text !== '' && !str_ends_with($this->text, ' ');
    }

    public function append(string|TextRun $part): void
    {
        $raw = is_string($part) ? $part : $part->text;
        $display = is_string($part) ? $part : $part->display($this->original ?? $this->text, $this->language);
        $trim = $this->text === '' || str_ends_with($this->text, ' ');
        $piece = preg_replace('/\s+/', ' ', $trim ? ltrim($display) : $display);
        if ($piece === '') {
            return;
        }

        // Color changes and break opportunities use offsets in the text
        // after whitespace collapses across <span> boundaries and <wbr> tags.
        $offset = strlen($this->text);
        if ($this->pendingBreak && $piece[0] !== ' ') {
            $this->breaks[$offset] = true;
        }
        $this->pendingBreak = false;
        $color = is_string($part) ? $this->baseColor : $part->color;
        $previous = $this->colors === [] ? $this->baseColor : $this->colors[array_key_last($this->colors)];
        if ($color !== $previous) {
            $this->colors[$offset] = $color;
        }
        if ($display !== $raw) {
            $this->original ??= $this->text;
            $this->original .= preg_replace('/\s+/', ' ', $trim ? ltrim($raw) : $raw);
        } elseif ($this->original !== null) {
            $this->original .= $piece;
        }
        $this->text .= $piece;
    }

    public function breaksFrom(int $offset): array
    {
        if ($offset === 0) {
            return $this->breaks;
        }
        $remaining = [];
        foreach ($this->breaks as $at => $_) {
            if ($at > $offset) {
                $remaining[$at - $offset] = true;
            }
        }

        return $remaining;
    }

    public function takeColors(int $offset, int $length): array
    {
        // When the sheet width changes, wrapping can resume mid-span.
        $first = $this->activeColor;
        $changes = [];
        while (($at = key($this->colors)) !== null && $at < $offset + $length) {
            $this->activeColor = $this->colors[$at];
            if ($at <= $offset) {
                $first = $this->activeColor;
            } else {
                $changes[$at - $offset] = $this->activeColor;
            }
            next($this->colors);
        }

        return [$first, $changes];
    }
}
