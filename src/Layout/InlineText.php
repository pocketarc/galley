<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\TextDecoration;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\HiddenStrings;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\SpaceMode;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapContext;
use PocketArc\Galley\Html\WrapMode;

final class InlineText
{
    // Line breaking requires one byte per glyph to keep style offsets aligned.
    public const string NO_BREAK_SPACE = "\xa0";

    public private(set) string $text = '';
    public private(set) array $breaks = [];
    public private(set) int $start = 0;
    private ?string $original = null;
    private ?string $label = null;
    private bool $labelSpace = false;
    private bool $continuedLabel = false;
    private bool $generatedBreak = false;
    private bool|TextRun $pendingBreak = false;
    public private(set) bool $hasHyphens = false;
    private ?WrapContext $wrapping = null;
    private array $wrapModes = [];
    private array $spaceModes = [];
    private SpaceStyle $lastSpaces;
    private ?array $pendingStrut = null;
    private array $styles = [];
    private array $fonts = [];
    private string $activeColor;
    private ?Language $activeLanguage = null;
    private ?TextDecoration $activeDecoration = null;
    private InlineBox $activeFont;
    private array $struts = [];
    private array $strings = [];
    private array $inlineStrings = [];
    public private(set) bool $variableHeight = false;

    public function __construct(
        private readonly string $baseColor,
        private readonly ?string $language,
        private readonly InlineBox $baseFont,
    ) {
        $this->lastSpaces = new SpaceStyle();
        $this->activeColor = $baseColor;
        $this->activeFont = $baseFont;
    }

    public function addStrings(HiddenStrings|ElementStrings $strings, ?int $offset = null): void
    {
        if ($strings instanceof HiddenStrings) {
            $this->strings[strlen($this->text)][] = $strings;
        } else {
            $this->inlineStrings[$offset ?? strlen($this->text)][] = $strings;
        }
    }

    public function placeStrings(Row $row, int $start, int $next, bool $last): void
    {
        while (($at = key($this->strings)) !== null && ($last || $at <= $this->start + $next)) {
            array_push($row->stringsAfter, ...$this->strings[$at]);
            next($this->strings);
        }
        $firstWord = null;
        $end = $this->start + $next - ($row->line->spaceAfter ? 1 : 0);
        while (($at = key($this->inlineStrings)) !== null && ($last || $at < $end)) {
            $firstWord ??= $this->start + $start + strspn($this->text, " \t", $start, $next - $start);
            if ($at <= $firstWord) {
                array_push($row->stringsBefore, ...$this->inlineStrings[$at]);
            } else {
                array_push($row->stringsAfter, ...$this->inlineStrings[$at]);
            }
            next($this->inlineStrings);
        }
    }

    public function opportunity(bool $afterMarker = false): void
    {
        if ($this->endsInCollapsedSpace()) {
            $this->setWrapMode(strlen($this->text) - 1, WrapMode::AllowSplits);
        } else {
            $this->pendingBreak = $afterMarker || $this->text !== '';
        }
    }

    private function endsInCollapsedSpace(): bool
    {
        return $this->lastSpaces->mode === SpaceMode::Collapse && str_ends_with($this->text, ' ');
    }

    private function setWrapMode(int $offset, WrapMode $mode): void
    {
        $previous = $this->wrapModes === [] ? WrapMode::AllowSplits : $this->wrapModes[array_key_last($this->wrapModes)];
        if ($previous !== $mode) {
            $this->wrapModes[$offset] = $mode;
        }
    }

    private function extendStrut(?array $strut, int $above, int $below): array
    {
        [$top, $bottom] = $strut ?? [$this->baseFont->above, $this->baseFont->below];

        return [max($top, $above), max($bottom, $below)];
    }

    private function emptyBox(InlineBox $box): void
    {
        // Defer an empty box's strut until the next text run resolves the break.
        if ($this->pendingBreak || $this->endsInCollapsedSpace()) {
            $this->pendingStrut = $this->extendStrut($this->pendingStrut, $box->above, $box->below);
        } else {
            $at = strlen($this->text);
            $this->struts[$at] = $this->extendStrut($this->struts[$at] ?? null, $box->above, $box->below);
        }
    }

    private function finishBreak(bool $beforeWord): void
    {
        $at = strlen($this->text);
        if ($this->pendingBreak && $beforeWord) {
            $this->breaks[$at] = $this->pendingBreak;
            if ($this->pendingBreak instanceof TextRun) {
                $this->hasHyphens = true;
            }
            // A zero-width box after a soft break belongs on the same line as the next character.
            ++$at;
        }
        if ($this->pendingStrut !== null) {
            $this->struts[$at] = $this->extendStrut($this->struts[$at] ?? null, ...$this->pendingStrut);
            $this->pendingStrut = null;
        }
        $this->pendingBreak = false;
    }

    public function append(string|TextRun|InlineBox $part): void
    {
        if ($part instanceof TextRun && $part->text === TextRun::SOFT_HYPHEN) {
            if ($this->pendingBreak === false && $this->text !== '' && !str_ends_with($this->text, ' ')
                && !str_ends_with($this->text, "\t") && !str_ends_with($this->text, self::NO_BREAK_SPACE)) {
                $this->pendingBreak = $part;
            }
            return;
        }
        $font = $part instanceof InlineBox ? $part : ($part->box ?? $this->baseFont);
        $addsHeight = $font->above > $this->baseFont->above || $font->below > $this->baseFont->below;
        $this->variableHeight = $this->variableHeight || $addsHeight;
        if ($part instanceof InlineBox) {
            if ($addsHeight) {
                $this->emptyBox($font);
            }
            return;
        }
        $raw = is_string($part) ? $part : $part->text;
        [$previous, $previousLanguage, $previousDecoration] = $this->styles === [] ? [$this->baseColor, null, null]
            : $this->styles[array_key_last($this->styles)];
        $display = is_string($part) ? $part
            : $part->display($this->original ?? $this->text, $this->language, $previousLanguage->tag ?? $this->language);
        $offset = strlen($this->text);
        $spaces = $part->spaces ?? SpaceMode::Collapse;
        $afterSpace = $this->endsInCollapsedSpace();
        if ($part->generated ?? false) {
            $this->beginLabel();
        } elseif ($this->label !== null) {
            $trimLabel = $spaces === SpaceMode::Collapse
                && ($this->labelSpace || ($this->label === '' && !$this->continuedLabel));
            $value = self::normalize($raw, $spaces, $trimLabel);
            if ($value !== '') {
                $this->label .= $value;
                $this->labelSpace = $spaces === SpaceMode::Collapse && str_ends_with($value, ' ');
            }
        }
        $piece = self::normalize($display, $spaces);
        $leadingSpace = $spaces === SpaceMode::Collapse && str_starts_with($piece, ' ');
        // When a line ends at a collapsed space, each inline box that contributed
        // a space still counts toward the line height.
        if ($addsHeight && $leadingSpace) {
            $at = $afterSpace ? $offset - 1 : $offset;
            $this->struts[$at] = $this->extendStrut($this->struts[$at] ?? null, $font->above, $font->below);
        }
        $trim = $leadingSpace && ($offset === 0 || $afterSpace);
        if ($trim) {
            $piece = substr($piece, 1);
        }
        $context = $part instanceof TextRun ? $part->wrapping : null;
        $mode = $context->mode ?? WrapMode::AllowSplits;
        // Spaces that collapse into one can have different wrapping rules.
        if ($trim && $afterSpace && $mode !== WrapMode::NoWrap) {
            $this->setWrapMode($offset - 1, WrapMode::AllowSplits);
        }
        if ($piece === '') {
            return;
        }

        if ($this->pendingBreak instanceof TextRun && ($piece[0] === ' ' || $piece[0] === "\t")) {
            $this->pendingBreak = false;
        }
        $breakPending = $this->pendingBreak;
        if ($this->pendingBreak || $this->pendingStrut !== null) {
            $this->finishBreak(beforeWord: !$leadingSpace);
        }
        if ($context !== null || $this->wrapping !== null) {
            // The nearest common ancestor controls breaks between letters. The element containing a space controls breaks at that space.
            $boundary = $spaces === SpaceMode::Collapse && $piece[0] === ' '
                ? $mode : WrapContext::between($this->wrapping, $context);
            $this->setWrapMode($offset, $breakPending === true ? WrapMode::AllowSplits : $boundary);
            if (strlen($piece) > 1) {
                $this->setWrapMode($offset + 1, $mode);
            }
            $this->wrapping = $context;
        }
        // Style offsets refer to text after whitespace collapses across inline elements.
        $tabSize = $spaces === SpaceMode::Collapse ? null : ($part->tabSize ?? null);
        if ($spaces !== $this->lastSpaces->mode || $tabSize !== $this->lastSpaces->tabSize) {
            $this->spaceModes[$offset] = $this->lastSpaces = new SpaceStyle($spaces, $tabSize);
        }
        $previousFont = $this->fonts === [] ? $this->baseFont : $this->fonts[array_key_last($this->fonts)];
        if ($font != $previousFont) {
            $this->fonts[$offset] = $font;
        }
        $color = is_string($part) ? $this->baseColor : $part->color;
        $language = $part instanceof TextRun ? $part->language : null;
        if ($language !== null && strcasecmp($language->tag, $this->language ?? '') === 0) {
            $language = null;
        }
        $decoration = $part instanceof TextRun ? $part->decoration : null;
        if ($color !== $previous || $language?->tag !== $previousLanguage?->tag
            || $decoration?->active !== $previousDecoration?->active
            || $decoration?->background !== $previousDecoration?->background) {
            $this->styles[$offset] = [$color, $language, $decoration];
        }
        if ($display !== $raw) {
            $this->original ??= $this->text;
            $this->original .= self::normalize($raw, $spaces, $trim);
        } elseif ($this->original !== null) {
            $this->original .= $piece;
        }
        $this->text .= $piece;
    }

    private function beginLabel(): void
    {
        // content() and default bookmark labels need the original text even when generated text changes the first letter.
        if ($this->label === null) {
            $this->label = $this->original ?? $this->text;
            $this->labelSpace = $this->endsInCollapsedSpace();
        }
    }

    public function continueLabel(self $next): void
    {
        // Generated line breaks must leave words in the original title intact.
        $this->beginLabel();
        $this->generatedBreak = true;
        $next->continuedLabel = $this->continuedLabel || $this->label !== '';
        $next->label = $this->labelSpace ? ' ' : '';
        $next->labelSpace = $this->labelSpace;
    }

    public function labelFor(bool $wraps, bool $keepEmpty): ?LabelText
    {
        if ($this->label === null) {
            return null;
        }
        // When a line spans sheets, only one row should supply its original text.
        if ($wraps) {
            return new LabelText('', false);
        }
        $text = $this->labelSpace ? substr($this->label, 0, -1) : $this->label;

        $endsLine = $keepEmpty && !$this->generatedBreak;

        return new LabelText($text, $endsLine && ($text !== '' || $this->continuedLabel), $endsLine);
    }

    private static function normalize(string $text, SpaceMode $spaces, bool $trim = false): string
    {
        $text = str_replace("\u{00a0}", self::NO_BREAK_SPACE, $text);
        if ($spaces !== SpaceMode::Collapse) {
            return strtr($text, "\r\f", '  ');
        }
        $collapsed = preg_replace('/[ \t\n\r\f]+/', ' ', $text);

        return $trim ? ltrim($collapsed, ' ') : $collapsed;
    }

    public function trimEnd(): void
    {
        $this->finishBreak(beforeWord: false);
        if ($this->endsInCollapsedSpace()) {
            $this->text = substr($this->text, 0, -1);
        }
    }

    public function slice(int $offset): self
    {
        $remaining = [];
        foreach ($this->breaks as $at => $break) {
            if ($at > $offset) {
                $remaining[$at - $offset] = $break;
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

    public function fonts(): array
    {
        return $this->changesInSlice($this->fonts);
    }

    public function spaceModes(): array
    {
        return $this->changesInSlice($this->spaceModes);
    }

    public function wrapModes(): array
    {
        $modes = $this->changesInSlice($this->wrapModes);
        while ($modes !== [] && $modes[array_key_first($modes)] === WrapMode::AllowSplits) {
            unset($modes[array_key_first($modes)]);
        }

        return $modes;
    }

    private function changesInSlice(array $changes): array
    {
        $length = strlen($this->text);
        if ($changes === [] || ($this->start === 0 && array_key_last($changes) < $length)) {
            return $changes;
        }
        $remaining = [];
        foreach ($changes as $at => $value) {
            if ($at >= $this->start + $length) {
                break;
            }
            $remaining[max(0, $at - $this->start)] = $value;
        }

        return $remaining;
    }

    public function takeStyles(int $offset, int $length, ?TextRun $hyphen = null): LineStyle
    {
        $last = $offset + $length === strlen($this->text);
        // When the sheet width changes, wrapping can resume mid-span.
        $offset += $this->start;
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
            [$this->activeColor, $this->activeLanguage, $this->activeDecoration] = $this->styles[$at];
            next($this->styles);
        }
        $firstColor = $this->activeColor;
        $colors = [];
        $languages = $this->activeLanguage === null ? [] : [0 => $this->activeLanguage];
        $decorations = $this->activeDecoration === null ? [] : [0 => $this->activeDecoration];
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
            if ($this->activeDecoration !== $active) {
                $decorations[$at - $offset] = $this->activeDecoration = $active;
            }
            next($this->styles);
        }

        if ($hyphen !== null) {
            $box = $hyphen->box ?? $this->baseFont;
            $above = max($above, $box->above);
            $below = max($below, $box->below);
            if ($box->face !== $this->activeFont->face) {
                $fonts[$length] = $box->face;
            }
            if ($box->sizePx !== $this->activeFont->sizePx) {
                $sizes[$length] = $box->sizePx;
            }
            if ($box->rise !== $this->activeFont->rise) {
                $rises[$length] = $box->rise;
            }
            if ($hyphen->color !== $this->activeColor) {
                $colors[$length] = $hyphen->color;
            }
            $language = $hyphen->language;
            if ($language !== null && strcasecmp($language->tag, $this->language ?? '') === 0) {
                $language = null;
            }
            if ($language?->tag !== $this->activeLanguage?->tag) {
                $languages[$length] = $language;
            }
            if ($hyphen->decoration !== $this->activeDecoration) {
                $decorations[$length] = $hyphen->decoration;
            }
        }

        return new LineStyle($firstColor, $firstFont, above: $above, below: $below,
            colorChanges: $colors, languageChanges: $languages, fontChanges: $fonts,
            decorationChanges: $decorations, sizeChanges: $sizes, riseChanges: $rises);
    }
}
