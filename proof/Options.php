<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

final readonly class Options
{
    private function __construct(public Rasterizer $rasterizer, public bool $checkCompression) {}

    public static function parse(?array $arguments): ?self
    {
        return match ($arguments) {
            [] => new self(Rasterizer::Poppler, false),
            ['--compress'] => new self(Rasterizer::Poppler, true),
            ['--ghostscript'] => new self(Rasterizer::Ghostscript, false),
            ['--ghostscript', '--compress'], ['--compress', '--ghostscript'] => new self(Rasterizer::Ghostscript, true),
            default => null,
        };
    }
}
