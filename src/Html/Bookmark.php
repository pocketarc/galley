<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\TextSource;

final readonly class Bookmark
{
    private function __construct(
        public int $level,
        private ?GeneratedText $label,
        private Element $element,
        public bool $open,
        private array $pseudo,
        public ?int $groupId,
    ) {}

    public static function forBlock(
        TextRole $role, array $style, Element $element, array $pseudo = [], ?int $groupId = null,
    ): ?self {
        $level = array_key_exists('bookmark-level', $style) ? $style['bookmark-level'] : $role->bookmarkLevel();

        return $level === null ? null : new self($level, $style['bookmark-label'] ?? null, $element,
            ($style['bookmark-state'] ?? 'open') === 'open', $pseudo, $groupId);
    }

    public function labelParts(): array
    {
        return $this->label?->resolve($this->element, $this->pseudo) ?? [TextSource::Text];
    }
}
