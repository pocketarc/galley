<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Layout\InlineBox;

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
            TextTransform::Uppercase => strtoupper($this->text),
            TextTransform::Lowercase => strtolower($this->text),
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
        $initial = $dutch ? '(?:[Ii][Jj]|[a-z])' : '[a-z]';
        $result = preg_replace_callback(
            "/(?<![A-Za-z0-9_])(?<![A-Za-z0-9_]['\x91\x92])".$initial.'/',
            static fn (array $match) => strtoupper($match[0]),
            $prefix.$this->text,
        );

        return substr($result, strlen($prefix));
    }
}
