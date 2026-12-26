<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

final readonly class Bookmark
{
    public bool $needsText;

    private function __construct(
        public int $level,
        public array $label,
        public bool $open,
    ) {
        $this->needsText = in_array(null, $label, true);
    }

    public static function forBlock(TextRole $role, array $style): ?self
    {
        $level = array_key_exists('bookmark-level', $style) ? $style['bookmark-level'] : $role->bookmarkLevel();

        return $level === null ? null : new self($level, $style['bookmark-label'] ?? [null],
            ($style['bookmark-state'] ?? 'open') === 'open');
    }
}
