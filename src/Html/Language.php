<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use InvalidArgumentException;
use PocketArc\Galley\PdfWriter;

final readonly class Language
{
    public function __construct(public string $tag)
    {
        if ($tag === '') {
            return;
        }
        if (strlen($tag) > PdfWriter::MAX_STRING_BYTES) {
            throw new InvalidArgumentException('The language tag exceeds 65,535 bytes.');
        }
        $subtags = explode('-', $tag);
        $primary = array_shift($subtags);
        $specialPrefix = $subtags !== [] && in_array(strtolower($primary), ['i', 'x'], true);
        if (!$specialPrefix && !preg_match('/\A[a-z]{2,8}\z/i', $primary)) {
            throw new InvalidArgumentException('The language tag is invalid.');
        }
        foreach ($subtags as $subtag) {
            if (!preg_match('/\A[a-z0-9]{1,8}\z/i', $subtag)) {
                throw new InvalidArgumentException('The language tag is invalid.');
            }
        }
    }
}
