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
}
