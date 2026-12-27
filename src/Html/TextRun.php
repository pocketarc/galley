<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Layout\InlineBox;
use PocketArc\Galley\WinAnsi;

final readonly class TextRun
{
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
            TextTransform::Uppercase => strtr($this->text, WinAnsi::LOWER, WinAnsi::UPPER),
            TextTransform::Lowercase => strtr($this->text, WinAnsi::UPPER, WinAnsi::LOWER),
            TextTransform::Capitalize => $this->capitalize($before, in_array($primary, ['nl', 'nld', 'dut'], true)),
        };
        if (in_array($primary, ['tr', 'tur', 'az', 'aze'], true)) {
            for ($i = 0; $i < strlen($display); ++$i) {
                if ($display[$i] !== $this->text[$i] && ($display[$i] === 'I' || $display[$i] === 'i')) {
                    throw new InvalidArgumentException('The requested case change requires a dotted capital I or a dotless small i.');
                }
            }
        }

        return $display;
    }

    private function capitalize(string $before, bool $dutch): string
    {
        // Recognizing an apostrophe within a word or a Dutch IJ can
        // require letters from an adjacent span.
        $prefix = substr($before, -3);
        $letters = WinAnsi::UPPER.WinAnsi::LOWER."\x88\xaa\xb8\xba";
        $word = '['.$letters.'0-9_]';
        $initial = '['.WinAnsi::LOWER.']';
        if ($dutch) {
            $initial = '(?:[Ii][Jj]|'.$initial.')';
        }
        $result = preg_replace_callback(
            "/(?<!$word)(?<!{$word}['\x91\x92])(?<![{$letters}]\xb7)".$initial.'/',
            static fn (array $match) => strtr($match[0], WinAnsi::LOWER, WinAnsi::UPPER),
            $prefix.$this->text,
        );

        return substr($result, strlen($prefix));
    }
}
