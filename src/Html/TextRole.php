<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

enum TextRole: string
{
    // Each case name must match the PDF structure type for its HTML tag.
    case P = 'p';
    case H1 = 'h1';
    case H2 = 'h2';
    case H3 = 'h3';
    case H4 = 'h4';
    case H5 = 'h5';
    case H6 = 'h6';

    public const array HEADING_LEVELS = [
        self::H1->value => 1,
        self::H2->value => 2,
        self::H3->value => 3,
        self::H4->value => 4,
        self::H5->value => 5,
        self::H6->value => 6,
    ];

    public function bookmarkLevel(): ?int
    {
        return self::HEADING_LEVELS[$this->value] ?? null;
    }
}
