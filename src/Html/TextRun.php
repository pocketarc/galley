<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Layout\InlineBox;
use PocketArc\Galley\Layout\LayoutTarget;
use PocketArc\Galley\WinAnsi;

final readonly class TextRun
{
    public const string CONTINUATION = "\0";
    public const string SOFT_HYPHEN = "\u{00ad}";

    public function __construct(
        public string $text,
        private TextTransform $transform,
        public string $color,
        public ?Language $language = null,
        public ?InlineBox $box = null,
        public array $decorations = [],
        public ?WrapContext $wrapping = null,
        public SpaceMode $spaces = SpaceMode::Collapse,
        public Length|int|null $tabSize = null,
        public bool $leader = false,
        public ?LayoutTarget $link = null,
    ) {}

    public function hyphen(): string
    {
        return $this->wrapping->hyphenCharacter ?? '-';
    }

    public function display(string $before, ?string $language): string
    {
        $language = $this->language->tag ?? $language;
        $primary = $language === null ? '' : strtolower(substr($language, 0, strcspn($language, '-')));
        $display = match ($this->transform) {
            TextTransform::None => $this->text,
            TextTransform::Uppercase => self::upper($this->text),
            TextTransform::Lowercase => strtr($this->text, WinAnsi::UPPER, WinAnsi::LOWER),
            TextTransform::Capitalize => $this->capitalize($before, in_array($primary, ['nl', 'nld', 'dut'], true)),
        };
        if (in_array($primary, ['tr', 'tur', 'az', 'aze'], true)) {
            $source = $this->sourceFor($display);
            for ($i = 0; $i < strlen($display); ++$i) {
                if ($display[$i] !== $source[$i] && ($display[$i] === 'I' || $display[$i] === 'i')) {
                    throw new InvalidArgumentException('The requested case change requires a dotted capital I or a dotless small i.');
                }
            }
        }

        return $display;
    }

    private static function upper(string $text, bool $initial = false): string
    {
        if (strpbrk($text, "\x83\xb5") !== false) {
            throw new InvalidArgumentException('Galley cannot print uppercase µ or ƒ with its built-in fonts.');
        }

        return str_replace("\xdf", $initial ? 'Ss' : 'SS', strtr($text, WinAnsi::LOWER, WinAnsi::UPPER));
    }

    public function sourceFor(string $display): string
    {
        if (strlen($display) === strlen($this->text)) {
            return $this->text;
        }

        // Use a source placeholder for the second letter of an expanded sharp s to keep style and line offsets aligned.
        $source = '';
        $start = 0;
        while (($at = strpos($this->text, "\xdf", $start)) !== false) {
            $source .= substr($this->text, $start, $at + 1 - $start);
            if ($display[strlen($source) - 1] === 'S') {
                $source .= self::CONTINUATION;
            }
            $start = $at + 1;
        }

        return $source.substr($this->text, $start);
    }

    private function capitalize(string $before, bool $dutch): string
    {
        // Recognizing an apostrophe within a word or a Dutch IJ can
        // require letters from an adjacent span.
        $prefix = substr(str_replace(self::CONTINUATION, '', substr($before, -6)), -3);
        $letters = WinAnsi::UPPER.WinAnsi::LOWER.WinAnsi::OTHER_LOWER."\x88\xaa\xb8\xba";
        $word = '['.$letters.'0-9_]';
        $initial = '['.WinAnsi::LOWER.WinAnsi::OTHER_LOWER.']';
        if ($dutch) {
            $initial = '(?:[Ii][Jj]|'.$initial.')';
        }
        $pattern = "/(?<!$word)(?<!{$word}['\x91\x92])(?<![{$letters}]\xb7)".$initial.'/';
        $text = $prefix.$this->text;
        $start = strlen($prefix);
        // Dutch IJ is the only case change that can affect both sides of a span boundary.
        if ($dutch && str_ends_with(strtolower($prefix), 'i')) {
            --$start;
        }
        $result = substr($prefix, 0, $start);
        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $start)) {
            [$letters, $at] = $match[0];
            $result .= substr($text, $start, $at - $start).self::upper($letters, true);
            $start = $at + strlen($letters);
        }

        return substr($result.substr($text, $start), strlen($prefix));
    }
}
