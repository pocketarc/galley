<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ColorMix
{
    private const string PERCENTAGE = '/([+-]?)('.LengthScale::NUMBER.')%[ \t\r\n\f]*/A';

    private ?LengthScale $percentage = null;
    private LengthScale $sum;
    private int $omitted = 0;
    private array $items = [];

    private function __construct(private readonly string $space, private readonly ?string $hue)
    {
        $this->sum = new LengthScale(0);
    }

    public static function read(string $value, int &$offset): ?self
    {
        if (!preg_match('/in[ \t\r\n\f]++/A', $value, $start, 0, $offset)) {
            return new self('oklab', null);
        }
        $offset += strlen($start[0]);
        $pattern = '/([a-z0-9-]++)'
            .'(?:[ \t\r\n\f]++(shorter|longer|increasing|decreasing)[ \t\r\n\f]++hue)?[ \t\r\n\f]*+,[ \t\r\n\f]*+/A';
        if (!preg_match($pattern, $value, $match, 0, $offset)) {
            return null;
        }
        $offset += strlen($match[0]);
        $polar = str_ends_with($match[1], 'lch');
        if (!$polar && isset($match[2])) {
            return null;
        }

        if (!in_array($match[1], [...Color::PREDEFINED, 'lab', 'oklab', 'lch', 'oklch'], true)) {
            return null;
        }
        // Weighted averaging commutes with the linear transformations among XYZ, linear Display P3, and linear
        // sRGB only when all channels are present.
        $space = match ($match[1]) {
            'xyz', 'xyz-d50', 'xyz-d65', 'display-p3-linear' => 'srgb-linear',
            default => $match[1],
        };

        return new self($space, $match[2] ?? ($polar ? 'shorter' : null));
    }

    public function readPercentage(string $value, int &$offset): bool
    {
        if (!preg_match(self::PERCENTAGE, $value, $match, 0, $offset)) {
            return true;
        }
        if ($this->percentage !== null) {
            return false;
        }
        $weight = (new LengthScale())->by($match[2], $match[1] === '-', false);
        if ($weight === null || $weight->sign < 0 || $weight->compare(new LengthScale(100)) > 0) {
            return false;
        }
        $this->percentage = $weight;
        $offset += strlen($match[0]);

        return true;
    }

    public function add(string|array $color): bool
    {
        if ($this->percentage === null) {
            ++$this->omitted;
        } else {
            $sum = $this->sum->plus($this->percentage, 1);
            if ($sum === null) {
                return false;
            }
            $this->sum = $sum;
        }
        $this->items[] = [$color, $this->percentage];
        $this->percentage = null;

        return true;
    }

    public function result(): array|string|null
    {
        $hundred = new LengthScale(100);
        $comparison = $this->sum->compare($hundred);
        $share = 0;
        if ($comparison < 0 && $this->omitted > 0) {
            $remaining = $hundred->plus($this->sum, -1);
            if ($remaining === null) {
                return null;
            }
            $share = $remaining->numerator / $remaining->denominator / $this->omitted;
        }

        $channels = [0, 0, 0];
        $hue = null;
        $first = null;
        $constant = true;
        $transparent = false;
        $total = 0;
        foreach ($this->items as [$color, $percentage]) {
            $weight = $percentage === null ? $share : $percentage->numerator / $percentage->denominator;
            if ($weight == 0) {
                continue;
            }
            if ($color === Color::TRANSPARENT) {
                $transparent = true;
                continue;
            }
            $rgb = is_array($color) ? $color : array_map(hexdec(...), str_split($color, 2));
            if ($first === null) {
                $first = $rgb;
            } elseif ($this->hue === 'longer' || $first != $rgb) {
                $constant = false;
            }
            $coordinates = SrgbGamut::mixCoordinates($this->space, $rgb);
            $total += $weight;
            $channels[0] += $weight * $coordinates[0];
            $channels[1] += $weight * $coordinates[1];
            if ($this->hue === null) {
                $channels[2] += $weight * $coordinates[2];
            } else {
                $hue = $this->interpolateHue($hue, $coordinates[2], $weight / $total);
            }
        }
        if ($total == 0) {
            return Color::TRANSPARENT;
        }
        if ($transparent || ($comparison < 0 && $this->omitted === 0)) {
            return null;
        }

        if ($constant) {
            return $first;
        }

        return SrgbGamut::mixChannels($this->space, [
            $channels[0] / $total,
            $channels[1] / $total,
            $this->hue === null ? $channels[2] / $total : $hue,
        ]);
    }

    private function interpolateHue(?float $from, ?float $to, float $progress): ?float
    {
        // For a neutral color, use the other color's hue during interpolation.
        if ($from === null || $to === null) {
            return $from ?? $to;
        }
        $delta = $to - $from;
        $delta += match ($this->hue) {
            'increasing' => $delta < 0 ? 360 : 0,
            'decreasing' => $delta > 0 ? -360 : 0,
            'longer' => abs($delta) >= 180 ? 0 : ($delta > 0 ? -360 : 360),
            default => abs($delta) <= 180 ? 0 : ($delta > 0 ? -360 : 360),
        };

        return fmod($from + $delta * $progress + 360, 360);
    }
}
