<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRun;

final class InlineText
{
    public private(set) string $text = '';
    public private(set) array $breaks = [];
    public private(set) int $start = 0;
    private ?string $original = null;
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
        [$previous, $previousLanguage] = $this->styles === [] ? [$this->baseColor, null]
            : $this->styles[array_key_last($this->styles)];
        $display = is_string($part) ? $part
            : $part->display($this->original ?? $this->text, $this->language, $previousLanguage->tag ?? $this->language);
        $trim = $this->text === '' || str_ends_with($this->text, ' ');
        $piece = self::collapse($display, $trim);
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
        if ($color !== $previous || $language?->tag !== $previousLanguage?->tag) {
            $this->styles[$offset] = [$color, $language];
        }
        if ($display !== $raw) {
            $this->original ??= $this->text;
            $this->original .= self::collapse($raw, $trim);
        } elseif ($this->original !== null) {
            $this->original .= $piece;
        }
        $this->text .= $piece;
    }

    private static function collapse(string $text, bool $trim): string
    {
        $collapsed = preg_replace('/\s+/', ' ', $text);

        return $trim ? ltrim($collapsed, ' ') : $collapsed;
    }

    public function trimEnd(): void
    {
        $this->text = rtrim($this->text, ' ');
    }

    public function slice(int $offset): self
    {
        $remaining = [];
        foreach ($this->breaks as $at => $_) {
            if ($at > $offset) {
                $remaining[$at - $offset] = true;
            }
        }

        $slice = clone $this;
        $slice->text = substr($this->text, $offset);
        $slice->breaks = $remaining;
        $slice->start += $offset;

        return $slice;
    }

    public function originalFor(int $offset, string $line): ?string
    {
        if ($this->original === null) {
            return null;
        }
        $source = substr($this->original, $this->start + $offset, strlen($line));

        return $source === $line ? null : $source;
    }

    public function takeStyles(int $offset, int $length): array
    {
        // When the sheet width changes, wrapping can resume mid-span.
        $offset += $this->start;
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
