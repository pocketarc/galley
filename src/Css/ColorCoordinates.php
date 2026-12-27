<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class ColorCoordinates
{
    private function __construct(
        private string $space,
        public array $values,
        public array $rgb,
        public ?float $alpha,
    ) {}

    public static function from(string $space, array $values, ?float $alpha = 255, ?array $channels = null): ?self
    {
        // Missing components are represented as zero during conversion. Before interpolation, replace them
        // with the corresponding values from the other color.
        $numeric = array_map(static fn (?float $value) => $value ?? 0, $values);
        $rgb = SrgbGamut::mixChannels($space, $numeric, $channels);

        return $rgb === null ? null : new self($space, $values, $rgb, $alpha);
    }

    public static function hex(string $color, float $alpha = 255): self
    {
        $rgb = array_map(hexdec(...), str_split($color, 2));

        return new self('srgb', $rgb, $rgb, $alpha);
    }

    public function withAlpha(float $alpha): self
    {
        return new self($this->space, $this->values, $this->rgb, $alpha);
    }

    public function convert(string $space): ?self
    {
        // An explicitly written hue on a neutral color is retained in the mixing space. A gray converted from
        // another space has no hue.
        if ($space === $this->space) {
            return $this;
        }

        $values = SrgbGamut::mixCoordinates($space, $this->rgb);
        if (!in_array(null, $this->values, true)) {
            return new self($space, $values, $this->rgb, $this->alpha);
        }

        // Components are paired by role in CSS Color 4. A missing red channel corresponds to X, and missing
        // saturation corresponds to chroma. Other components are carried over only when the whole set is
        // missing.
        $source = self::components($this->space);
        $target = self::components($space);
        $remaining = array_diff($source, $target);
        $missingSet = array_all(array_keys($remaining), fn (int $index) => $this->values[$index] === null);
        foreach ($target as $index => $component) {
            $match = array_search($component, $source, true);
            if ($match === false ? $missingSet : $this->values[$match] === null) {
                $values[$index] = null;
            }
        }

        return self::from($space, $values, $this->alpha);
    }

    public function fillFrom(self $other): ?self
    {
        $values = $this->values;
        $alpha = $this->alpha ?? $other->alpha;
        foreach ($other->values as $index => $value) {
            $values[$index] ??= $value;
        }
        if ($values === $this->values && $alpha === $this->alpha) {
            return $this;
        }
        $onlyNeutralHue = str_ends_with($this->space, 'lch') && $this->values[1] === 0
            && $values[0] === $this->values[0];
        if ($values === $this->values || $onlyNeutralHue) {
            return new self($this->space, $values, $this->rgb, $alpha);
        }

        return self::from($this->space, $values, $alpha);
    }

    private static function components(string $space): array
    {
        return match ($space) {
            'hsl' => ['chroma', 'lightness', 'hue'],
            'hwb' => ['white', 'black', 'hue'],
            'lch', 'oklch' => ['lightness', 'chroma', 'hue'],
            'lab', 'oklab' => ['lightness', 'a', 'b'],
            default => ['red', 'green', 'blue'],
        };
    }
}
