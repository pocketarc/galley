<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class LayoutTarget
{
    public array $names = [];
    public private(set) bool $page = false;
    public private(set) bool $initial = false;
    public private(set) bool $pageInContent = false;
    public private(set) bool $totalInContent = false;
    public private(set) bool $initialInContent = false;
    public int $topPx = 0;
    public int $bottomPx = 0;

    public function __construct(public readonly string $key) {}

    public function requestPage(bool $inContent, bool $total = false): void
    {
        $this->page = true;
        if (!$inContent) {
            return;
        }
        if ($total) {
            $this->totalInContent = true;
        } else {
            $this->pageInContent = true;
        }
    }

    public function requestInitial(bool $inContent): void
    {
        $this->initial = true;
        $this->initialInContent = $this->initialInContent || $inContent;
    }
}
