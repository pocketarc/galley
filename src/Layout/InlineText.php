<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRun;

final class InlineText
{
    public private(set) string $text = '';
    public private(set) ?string $original = null;
    private array $breaks = [];
    private bool $pendingBreak = false;
    private array $styles = [];
    private string $activeColor;
    private ?Language $activeLanguage = null;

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

        // Color and language offsets refer to the text after whitespace
        // collapses across span boundaries.
        $offset = strlen($this->text);
        if ($this->pendingBreak && $piece[0] !== ' ') {
            $this->breaks[$offset] = true;
        }
        $this->pendingBreak = false;
        $color = is_string($part) ? $this->baseColor : $part->color;
        $language = $part instanceof TextRun ? $part->language : null;
        if ($language !== null && strcasecmp($language->tag, $this->language ?? '') === 0) {
            $language = null;
        }
        [$previous, $previousLanguage] = $this->styles === [] ? [$this->baseColor, null]
            : $this->styles[array_key_last($this->styles)];
        if ($color !== $previous || $language?->tag !== $previousLanguage?->tag) {
            $this->styles[$offset] = [$color, $language];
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

    public function takeStyles(int $offset, int $length): array
    {
        // A change in sheet width can force rewrapping mid-span.
        while (($at = key($this->styles)) !== null && $at <= $offset) {
            [$this->activeColor, $this->activeLanguage] = $this->styles[$at];
            next($this->styles);
        }
        $first = $this->activeColor;
        $colors = [];
        $languages = $this->activeLanguage === null ? [] : [0 => $this->activeLanguage];
        while (($at = key($this->styles)) !== null && $at < $offset + $length) {
            [$color, $language] = $this->styles[$at];
            if ($this->activeColor !== $color) {
                $colors[$at - $offset] = $color;
                $this->activeColor = $color;
            }
            if ($this->activeLanguage?->tag !== $language?->tag) {
                $languages[$at - $offset] = $language;
                $this->activeLanguage = $language;
            }
            next($this->styles);
        }

        return [$first, $colors, $languages];
    }
}
