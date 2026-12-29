<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class LayoutTarget
{
    public array $names = [];
    public private(set) bool $page = false;
    public private(set) bool $initial = false;
    public private(set) bool $pageInContent = false;
    public private(set) bool $initialInContent = false;
    public int $topPx = 0;
    public int $bottomPx = 0;

    public function __construct(public readonly string $key) {}

    public function requestPage(bool $inContent): void
    {
        $this->page = true;
        $this->pageInContent = $this->pageInContent || $inContent;
    }

    public function requestInitial(bool $inContent): void
    {
        $this->initial = true;
        $this->initialInContent = $this->initialInContent || $inContent;
    }
}
