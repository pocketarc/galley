<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextDecoration;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Layout\InlineBox;

final readonly class TextRun
{
    private const array DUTCH = ['nl', 'nld', 'dut'];

    public function __construct(
        public string $text,
        private TextTransform $transform,
        public string $color,
        public ?Language $language = null,
        public ?InlineBox $box = null,
        public ?TextDecoration $decoration = null,
        public ?WrapContext $wrapping = null,
        public SpaceMode $spaces = SpaceMode::Collapse,
        public Length|int|null $tabSize = null,
    ) {}

    public function display(string $before, ?string $language, ?string $previousLanguage = null): string
    {
        $primary = self::primary($this->language->tag ?? $language);
        $display = match ($this->transform) {
            TextTransform::None => $this->text,
            TextTransform::Uppercase => strtoupper($this->text),
            TextTransform::Lowercase => strtolower($this->text),
            TextTransform::Capitalize => $this->capitalize($before, in_array($primary, self::DUTCH, true), $previousLanguage),
        };
        if (in_array($primary, ['tr', 'tur', 'az', 'aze'], true)) {
            for ($i = 0; $i < strlen($display); ++$i) {
                if ($display[$i] !== $this->text[$i] && ($display[$i] === 'I' || $display[$i] === 'i')) {
                    throw new InvalidArgumentException(
                        'Galley cannot change the case of this letter because it does not support the resulting character.'
                    );
                }
            }
        }

        return $display;
    }

    private static function primary(?string $language): string
    {
        return $language === null ? '' : strtolower(substr($language, 0, strcspn($language, '-')));
    }

    private function capitalize(string $before, bool $dutch, ?string $previousLanguage): string
    {
        // A non-Dutch prefix still affects word boundaries, but its final 'i' cannot form a Dutch 'ij'.
        $prefix = substr($before, -3);
        $start = strlen($prefix);
        if ($dutch && in_array(self::primary($previousLanguage), self::DUTCH, true)) {
            --$start;
        }
        $initial = $dutch ? '(?:[Ii][Jj]|[a-z])' : '[a-z]';
        $result = preg_replace_callback(
            "/(?<![A-Za-z0-9_])(?<![A-Za-z0-9_]')".$initial.'/',
            static fn (array $match) => $match[0][1] < $start ? $match[0][0] : strtoupper($match[0][0]),
            $prefix.$this->text,
            flags: PREG_OFFSET_CAPTURE,
        );

        return substr($result, strlen($prefix));
    }
}
