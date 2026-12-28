<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\ExternalLink;
use PocketArc\Galley\Html\InternalLink;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\SpaceMode;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapContext;
use PocketArc\Galley\Html\WrapMode;

final class InlineText
{
    // Each nonbreaking space must occupy one byte to keep style offsets aligned with glyphs during line breaking.
    public const string NO_BREAK_SPACE = "\xa0";

    public private(set) string $text = '';
    public private(set) ?string $original = null;
    private array $breaks = [];
    public private(set) ?array $leader = null;
    private bool|TextRun $pendingBreak = false;
    public private(set) bool $hasHyphens = false;
    private ?WrapContext $wrapping = null;
    private array $wrapModes = [];
    private array $spaceModes = [];
    private array $lastSpaces = [SpaceMode::Collapse, null];
    private array $styles = [];
    private array $fonts = [];
    private string $activeColor;
    private ?Language $activeLanguage = null;
    private array $activeDecorations = [];
    private InternalLink|ExternalLink|null $activeLink = null;
    private InlineBox $activeFont;
    private array $struts = [];
    private array $strings = [];
    // Advancing a copied array's internal pointer would make PHP duplicate all remaining styles.
    private ?array $fontOffsets = null;
    private int $fontIndex = 0;
    private ?array $styleOffsets = null;
    private int $styleIndex = 0;
    private ?array $strutOffsets = null;
    private int $strutIndex = 0;
    private int $stringIndex = 0;
    public private(set) bool $variableHeight = false;

    public function __construct(
        private readonly string $baseColor,
        private readonly ?string $language,
        private readonly InlineBox $baseFont,
    ) {
        $this->activeColor = $baseColor;
        $this->activeFont = $baseFont;
    }

    public function addStrings(ElementStrings $strings): void
    {
        $this->strings[] = [strlen($this->text), $strings];
    }

    public function placeStrings(Row $row, int $start, int $end, bool $last): void
    {
        while (($entry = $this->strings[$this->stringIndex] ?? null) !== null) {
            [$at, $strings] = $entry;
            // The space before an inline element can stay on the previous sheet when its first word wraps.
            if (!$last && ($strings->inline ? $at >= $end : $at > $end + ($row->line->spaceAfter ? 1 : 0))) {
                break;
            }
            // string(name, start) can return a new value if it starts the sheet's first line.
            if ($at <= $start) {
                $row->stringsBefore[] = $strings;
            } else {
                $row->stringsAfter[] = $strings;
            }
            ++$this->stringIndex;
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
        return $this->lastSpaces[0] === SpaceMode::Collapse && str_ends_with($this->text, ' ');
    }

    public function textFrom(int $offset): string
    {
        if ($this->endsInCollapsedSpace()) {
            return substr($this->text, $offset, -1);
        }

        return $offset === 0 ? $this->text : substr($this->text, $offset);
    }

    private static function normalize(string $text, SpaceMode $spaces, bool $trim): string
    {
        return $spaces === SpaceMode::Collapse
            ? preg_replace('/[ \t\n\r\f]+/', ' ', $trim ? ltrim($text) : $text)
            : strtr($text, "\r\f", '  ');
    }

    private function setWrapMode(int $offset, WrapMode $mode): void
    {
        $previous = $this->wrapModes === [] ? WrapMode::AllowSplits : $this->wrapModes[array_key_last($this->wrapModes)];
        if ($previous !== $mode) {
            $this->wrapModes[$offset] = $mode;
        }
    }

    private function strut(InlineBox $box): void
    {
        $at = strlen($this->text);
        $this->struts[$at][] = $box;
    }

    public function append(string|TextRun|InlineBox $part): void
    {
        if ($part instanceof TextRun && $part->text === TextRun::SOFT_HYPHEN) {
            if ($this->pendingBreak === false && $this->text !== '' && !str_ends_with($this->text, ' ')
                && !str_ends_with($this->text, "\t")) {
                $this->pendingBreak = $part;
            }
            return;
        }
        $font = $part instanceof InlineBox ? $part : ($part->box ?? $this->baseFont);
        if ($font->subtree !== null || $font->above > $this->baseFont->above || $font->below > $this->baseFont->below) {
            $this->variableHeight = true;
            if ($part instanceof InlineBox) {
                $this->strut($font);
            }
        }
        if ($part instanceof InlineBox) {
            return;
        }
        if ($part instanceof TextRun && $part->leader) {
            if (trim($this->text) === '') {
                return;
            }
            if ($this->leader !== null) {
                throw new InvalidArgumentException('Only one leader is allowed per line.');
            }
        }
        $display = is_string($part) ? $part : $part->display($this->original ?? $this->text, $this->language);
        $raw = is_string($part) ? $part : $part->sourceFor($display);
        $spaces = $part->spaces ?? SpaceMode::Collapse;
        $trim = $spaces === SpaceMode::Collapse && ($this->text === '' || $this->endsInCollapsedSpace());
        $piece = self::normalize($display, $spaces, $trim);
        $context = $part->wrapping ?? null;
        $mode = $context->mode ?? WrapMode::AllowSplits;
        // Spaces that collapse into one can have different wrapping rules.
        if ($trim && $mode !== WrapMode::NoWrap && $this->text !== '' && ltrim($display) !== $display) {
            $this->setWrapMode(strlen($this->text) - 1, WrapMode::AllowSplits);
        }
        if ($piece === '') {
            if ($font !== $this->baseFont) {
                $this->strut($font);
            }
            return;
        }

        // Style offsets refer to text after whitespace collapses across inline elements.
        $offset = strlen($this->text);
        if ($part instanceof TextRun && $part->leader) {
            $this->leader = [$offset, strlen($piece), $mode !== WrapMode::NoWrap];
        }
        $tabSize = $spaces === SpaceMode::Collapse ? null : ($part->tabSize ?? null);
        if ($spaces !== $this->lastSpaces[0] || $tabSize !== $this->lastSpaces[1]) {
            $this->spaceModes[$offset] = $this->lastSpaces = [$spaces, $tabSize];
        }
        $collapsed = $piece[0] === ' ' && $spaces === SpaceMode::Collapse;
        if ($this->pendingBreak instanceof TextRun && ($piece[0] === ' ' || $piece[0] === "\t")) {
            $this->pendingBreak = false;
        }
        if ($this->pendingBreak && !$collapsed) {
            $this->breaks[$offset] = $this->pendingBreak;
            if ($this->pendingBreak instanceof TextRun) {
                $this->hasHyphens = true;
            }
        }
        if ($context !== null || $this->wrapping !== null) {
            // The nearest common ancestor controls breaks between letters. The element containing a space controls breaks at that space.
            $boundary = $collapsed ? $mode : WrapContext::between($this->wrapping, $context);
            $this->setWrapMode($offset, $this->pendingBreak === true ? WrapMode::AllowSplits : $boundary);
            if (strlen($piece) > 1) {
                $this->setWrapMode($offset + 1, $mode);
            }
            $this->wrapping = $context;
        }
        $this->pendingBreak = false;
        $previousFont = $this->fonts === [] ? $this->baseFont : $this->fonts[array_key_last($this->fonts)];
        // Measure each span separately because descendants can have different heights even when the spans
        // share a style.
        if ($font->subtree !== $previousFont->subtree || $font != $previousFont) {
            $this->fonts[$offset] = $font;
        }
        $color = is_string($part) ? $this->baseColor : $part->color;
        $language = $part instanceof TextRun ? $part->language : null;
        if ($language !== null && strcasecmp($language->tag, $this->language ?? '') === 0) {
            $language = null;
        }
        $decorations = $part instanceof TextRun ? $part->decorations : [];
        $link = $part->link ?? null;
        [$previous, $previousLanguage, $previousDecorations, $previousLink] = $this->styles === []
            ? [$this->baseColor, null, [], null] : $this->styles[array_key_last($this->styles)];
        if ($color !== $previous || $language?->tag !== $previousLanguage?->tag
            || $decorations !== $previousDecorations || $link !== $previousLink) {
            $this->styles[$offset] = [$color, $language, $decorations, $link];
        }
        if ($display !== $raw) {
            $this->original ??= $this->text;
            $source = self::normalize($raw, $spaces, $trim);
            // Keep both letters of one sharp s on the same line, including with `line-break: anywhere`.
            $at = 0;
            while (($at = strpos($source, TextRun::CONTINUATION, $at)) !== false) {
                $this->setWrapMode($offset + $at, WrapMode::NoWrap);
                ++$at;
                $this->setWrapMode($offset + $at, $mode);
            }
            $this->original .= $source;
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
        foreach ($this->breaks as $at => $break) {
            if ($at > $offset) {
                $remaining[$at - $offset] = $break;
            }
        }

        return $remaining;
    }

    public function fontsFrom(int $offset, int $length): array
    {
        return self::changesFrom($this->fonts, $offset, $length);
    }

    public function spaceModesFrom(int $offset, int $length): array
    {
        return self::changesFrom($this->spaceModes, $offset, $length);
    }

    public function wrapModesFrom(int $offset, int $length): array
    {
        return self::changesFrom($this->wrapModes, $offset, $length);
    }

    private static function changesFrom(array $changes, int $offset, int $length): array
    {
        if ($changes === [] || ($offset === 0 && array_key_last($changes) < $length)) {
            return $changes;
        }
        $remaining = [];
        foreach ($changes as $at => $value) {
            if ($at >= $offset + $length) {
                break;
            }
            $remaining[max(0, $at - $offset)] = $value;
        }

        return $remaining;
    }

    public function takeStyles(int $offset, int $length, bool $last, ?TextRun $hyphen = null): array
    {
        $this->fontOffsets ??= array_keys($this->fonts);
        $this->styleOffsets ??= array_keys($this->styles);
        $this->strutOffsets ??= array_keys($this->struts);

        // A change in sheet width can force rewrapping mid-span.
        while (($at = $this->fontOffsets[$this->fontIndex] ?? null) !== null && $at <= $offset) {
            $this->activeFont = $this->fonts[$at];
            ++$this->fontIndex;
        }
        $firstFont = $this->activeFont;
        $boxes = [$firstFont];
        $fonts = $sizes = [];
        while (($at = $this->fontOffsets[$this->fontIndex] ?? null) !== null && $at < $offset + $length) {
            $next = $this->fonts[$at];
            $boxes[$at - $offset] = $next;
            if ($next->face !== $this->activeFont->face) {
                $fonts[$at - $offset] = $next->face;
            }
            if ($next->sizePx !== $this->activeFont->sizePx) {
                $sizes[$at - $offset] = $next->sizePx;
            }
            $this->activeFont = $next;
            ++$this->fontIndex;
        }
        $struts = [];
        while (($at = $this->strutOffsets[$this->strutIndex] ?? null) !== null
            && ($last || $at <= $offset + $length)) {
            array_push($struts, ...$this->struts[$at]);
            ++$this->strutIndex;
        }
        while (($at = $this->styleOffsets[$this->styleIndex] ?? null) !== null && $at <= $offset) {
            [$this->activeColor, $this->activeLanguage, $this->activeDecorations, $this->activeLink] = $this->styles[$at];
            ++$this->styleIndex;
        }
        $first = $this->activeColor;
        $colors = [];
        $languages = $this->activeLanguage === null ? [] : [0 => $this->activeLanguage];
        $links = $this->activeLink === null ? [] : [0 => $this->activeLink];
        $decorations = $this->activeDecorations === [] ? [] : [0 => $this->activeDecorations];
        while (($at = $this->styleOffsets[$this->styleIndex] ?? null) !== null && $at < $offset + $length) {
            [$color, $language, $active, $link] = $this->styles[$at];
            if ($link !== $this->activeLink) {
                $links[$at - $offset] = $this->activeLink = $link;
            }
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
            ++$this->styleIndex;
        }

        if ($hyphen !== null) {
            $box = $hyphen->box ?? $this->baseFont;
            $boxes[$length] = $box;
            if ($box->face !== $this->activeFont->face) {
                $fonts[$length] = $box->face;
            }
            if ($box->sizePx !== $this->activeFont->sizePx) {
                $sizes[$length] = $box->sizePx;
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
            if ($hyphen->link !== $this->activeLink) {
                $links[$length] = $hyphen->link;
            }
            if ($hyphen->decorations !== $this->activeDecorations) {
                $decorations[$length] = $hyphen->decorations;
            }
        }

        return [$first, $colors, $languages, $firstFont, $fonts, $decorations, $sizes, $boxes, $struts, $links];
    }
}
