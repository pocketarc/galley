<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class LabelText
{
    public function __construct(public string $text, public bool $spaceAfter, public bool $endsLine = false) {}
}
