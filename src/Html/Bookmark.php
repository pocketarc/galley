<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\TextSource;

final readonly class Bookmark
{
    public bool $needsText;
    public bool $needsInitial;

    private function __construct(
        public int $level,
        public array $label,
        public bool $open,
    ) {
        $this->needsText = in_array(TextSource::Text, $label, true);
        $this->needsInitial = in_array(TextSource::FirstLetter, $label, true);
    }

    public static function forBlock(TextRole $role, array $style): ?self
    {
        $level = array_key_exists('bookmark-level', $style) ? $style['bookmark-level'] : $role->bookmarkLevel();

        return $level === null ? null : new self($level, $style['bookmark-label'] ?? [TextSource::Text],
            ($style['bookmark-state'] ?? 'open') === 'open');
    }
}
