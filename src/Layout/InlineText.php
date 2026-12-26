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
    private array $fonts = [];
    private string $activeColor;
    private ?Language $activeLanguage = null;
    private array $activeDecorations = [];
    private InlineBox $activeFont;
    private array $struts = [];
    public private(set) bool $variableHeight = false;

    public function __construct(
        private readonly string $baseColor,
        private readonly ?string $language,
        private readonly InlineBox $baseFont,
    ) {
        $this->activeColor = $baseColor;
        $this->activeFont = $baseFont;
    }

    public function opportunity(): void
    {
        $this->pendingBreak = $this->text !== '' && !str_ends_with($this->text, ' ');
    }

    private function strut(InlineBox $box): void
    {
        $at = strlen($this->text);
        [$above, $below] = $this->struts[$at] ?? [$this->baseFont->above, $this->baseFont->below];
        $this->struts[$at] = [max($above, $box->above), max($below, $box->below)];
    }

    public function append(string|TextRun|InlineBox $part): void
    {
        $font = $part instanceof InlineBox ? $part : ($part->box ?? $this->baseFont);
        if ($font->above > $this->baseFont->above || $font->below > $this->baseFont->below) {
            $this->variableHeight = true;
            if ($part instanceof InlineBox) {
                $this->strut($font);
            }
        }
        if ($part instanceof InlineBox) {
            return;
        }
        $raw = is_string($part) ? $part : $part->text;
        $display = is_string($part) ? $part : $part->display($this->original ?? $this->text, $this->language);
        $trim = $this->text === '' || str_ends_with($this->text, ' ');
        $piece = preg_replace('/\s+/', ' ', $trim ? ltrim($display) : $display);
        if ($piece === '') {
            if ($font !== $this->baseFont) {
                $this->strut($font);
            }
            return;
        }

        // Style offsets refer to text after whitespace collapses across inline elements.
        $offset = strlen($this->text);
        if ($this->pendingBreak && $piece[0] !== ' ') {
            $this->breaks[$offset] = true;
        }
        $this->pendingBreak = false;
        $previousFont = $this->fonts === [] ? $this->baseFont : $this->fonts[array_key_last($this->fonts)];
        if ($font != $previousFont) {
            $this->fonts[$offset] = $font;
        }
        $color = is_string($part) ? $this->baseColor : $part->color;
        $language = $part instanceof TextRun ? $part->language : null;
        if ($language !== null && strcasecmp($language->tag, $this->language ?? '') === 0) {
            $language = null;
        }
        $decorations = $part instanceof TextRun ? $part->decorations : [];
        [$previous, $previousLanguage, $previousDecorations] = $this->styles === [] ? [$this->baseColor, null, []]
            : $this->styles[array_key_last($this->styles)];
        if ($color !== $previous || $language?->tag !== $previousLanguage?->tag || $decorations !== $previousDecorations) {
            $this->styles[$offset] = [$color, $language, $decorations];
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

    public function fontsFrom(int $offset, int $length): array
    {
        if ($this->fonts === [] || ($offset === 0 && array_key_last($this->fonts) < $length)) {
            return $this->fonts;
        }
        $remaining = [];
        foreach ($this->fonts as $at => $font) {
            if ($at >= $offset + $length) {
                break;
            }
            $remaining[max(0, $at - $offset)] = $font;
        }

        return $remaining;
    }

    public function takeStyles(int $offset, int $length, bool $last): array
    {
        // A change in sheet width can force rewrapping mid-span.
        while (($at = key($this->fonts)) !== null && $at <= $offset) {
            $this->activeFont = $this->fonts[$at];
            next($this->fonts);
        }
        $firstFont = $this->activeFont;
        $above = max($this->baseFont->above, $firstFont->above);
        $below = max($this->baseFont->below, $firstFont->below);
        $fonts = $sizes = [];
        $rises = $firstFont->rise === 0 ? [] : [0 => $firstFont->rise];
        while (($at = key($this->fonts)) !== null && $at < $offset + $length) {
            $next = $this->fonts[$at];
            $above = max($above, $next->above);
            $below = max($below, $next->below);
            if ($next->face !== $this->activeFont->face) {
                $fonts[$at - $offset] = $next->face;
            }
            if ($next->sizePx !== $this->activeFont->sizePx) {
                $sizes[$at - $offset] = $next->sizePx;
            }
            if ($next->rise !== $this->activeFont->rise) {
                $rises[$at - $offset] = $next->rise;
            }
            $this->activeFont = $next;
            next($this->fonts);
        }
        while (($at = key($this->struts)) !== null && ($last || $at <= $offset + $length)) {
            [$top, $bottom] = $this->struts[$at];
            $above = max($above, $top);
            $below = max($below, $bottom);
            next($this->struts);
        }
        while (($at = key($this->styles)) !== null && $at <= $offset) {
            [$this->activeColor, $this->activeLanguage, $this->activeDecorations] = $this->styles[$at];
            next($this->styles);
        }
        $first = $this->activeColor;
        $colors = [];
        $languages = $this->activeLanguage === null ? [] : [0 => $this->activeLanguage];
        $decorations = $this->activeDecorations === [] ? [] : [0 => $this->activeDecorations];
        while (($at = key($this->styles)) !== null && $at < $offset + $length) {
            [$color, $language, $active] = $this->styles[$at];
            if ($this->activeColor !== $color) {
                $colors[$at - $offset] = $color;
                $this->activeColor = $color;
            }
            if ($this->activeLanguage?->tag !== $language?->tag) {
                $languages[$at - $offset] = $language;
                $this->activeLanguage = $language;
            }
            if ($this->activeDecorations !== $active) {
                $decorations[$at - $offset] = $this->activeDecorations = $active;
            }
            next($this->styles);
        }

        return [$first, $colors, $languages, $firstFont, $fonts, $decorations, $sizes, $rises, $above, $below];
    }
}
