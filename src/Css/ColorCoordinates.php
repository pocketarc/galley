<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class ColorCoordinates
{
    private function __construct(private string $space, public array $values, public array $rgb)
    {
    }

    public static function from(string $space, array $values, ?array $channels = null): ?self
    {
        $rgb = SrgbGamut::mixChannels($space, $values, $channels);

        return $rgb === null ? null : new self($space, $values, $rgb);
    }

    public static function hex(string $color): self
    {
        $rgb = array_map(hexdec(...), str_split($color, 2));

        return new self('srgb', $rgb, $rgb);
    }

    public function convert(string $space): self
    {
        // An explicitly written hue on a neutral color is retained in the mixing space. A gray converted from
        // another space has no hue.
        if ($space === $this->space) {
            return $this;
        }

        return new self($space, SrgbGamut::mixCoordinates($space, $this->rgb), $this->rgb);
    }
}
