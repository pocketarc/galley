<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ColorMix
{
    private const string PERCENTAGE = '/([+-]?)('.LengthScale::NUMBER.')%\s*/A';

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
        if (!preg_match('/in\s++/A', $value, $start, 0, $offset)) {
            return new self('oklab', null);
        }
        $offset += strlen($start[0]);
        $pattern = '/([a-z0-9-]++)'
            .'(?:\s++(shorter|longer|increasing|decreasing)\s++hue)?\s*+,\s*+/A';
        if (!preg_match($pattern, $value, $match, 0, $offset)) {
            return null;
        }
        $offset += strlen($match[0]);
        $polar = in_array($match[1], ['hsl', 'hwb', 'lch', 'oklch'], true);
        if (!$polar && isset($match[2])) {
            return null;
        }

        if (!$polar && !in_array($match[1], [...Color::PREDEFINED, 'lab', 'oklab'], true)) {
            return null;
        }
        $space = $match[1] === 'xyz' ? 'xyz-d65' : $match[1];

        return new self($space, $match[2] ?? ($polar ? 'shorter' : null));
    }

    public function readPercentage(string $value, int &$offset): bool
    {
        if (preg_match(self::PERCENTAGE, $value, $match, 0, $offset)) {
            $weight = (new LengthScale())->by($match[2], $match[1] === '-', false);
            if ($weight === null || $weight->sign < 0 || $weight->compare(new LengthScale(100)) > 0) {
                return false;
            }
            $offset += strlen($match[0]);
        } else {
            $weight = CalculationParser::percentage($value, $offset);
            if ($weight === null) {
                return true;
            }
            // In CSS, a calculated share is limited only after the whole expression is evaluated. A literal
            // outside 0% to 100% is invalid.
            $weight = LengthScale::choose('clamp', [new LengthScale(0), $weight, new LengthScale(100)]);
        }
        if ($this->percentage !== null) {
            return false;
        }
        $this->percentage = $weight;

        return true;
    }

    public function add(string|ColorCoordinates $color): bool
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
        if (is_string($color)) {
            $color = $color === Color::TRANSPARENT ? ColorCoordinates::hex(Color::BLACK, 0) : ColorCoordinates::hex($color);
        }
        $this->items[] = [$color, $this->percentage];
        $this->percentage = null;

        return true;
    }

    public function result(bool $partial): ?ColorCoordinates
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

        $space = $this->space;
        // A missing X, Y, or Z must be filled in XYZ before conversion to sRGB. Use a linear sRGB average only
        // when all components are present.
        if (in_array($space, ['xyz-d50', 'xyz-d65', 'display-p3-linear'], true)
            && !array_any($this->items, static fn (array $item) => in_array(null, $item[0]->values, true))) {
            $space = 'srgb-linear';
        }

        $result = null;
        $total = 0;
        // Each pair's result becomes the first color of the next pair. Reordering the colors changes the
        // result for missing components, including in rectangular spaces.
        foreach ($this->items as [$color, $percentage]) {
            $weight = $percentage === null ? $share : $percentage->numerator / $percentage->denominator;
            $next = $color->convert($space);
            if ($next === null) {
                return null;
            }
            $result = $result === null ? $next : $this->pair($space, $result, $next, $total, $weight, $partial);
            if ($result === null) {
                return null;
            }
            $total += $weight;
        }
        if ($result === null) {
            return null;
        }
        if ($total == 0) {
            return $result->withAlpha(0);
        }
        if ($result->alpha !== null && $result->alpha > 0) {
            $scale = $comparison < 0 && $this->omitted === 0;
            if (!$partial && ($scale || $result->alpha < 255)) {
                return null;
            }
            if ($scale) {
                return $result->withAlpha($result->alpha * ($total / 100));
            }
        }

        return $result;
    }

    private function pair(
        string $space,
        ColorCoordinates $a,
        ColorCoordinates $b,
        float $left,
        float $right,
        bool $partial,
    ): ?ColorCoordinates {
        // A missing component can come from a color with zero weight.
        if ($right == 0 && $left > 0) {
            return $a->fillFrom($b);
        }
        if ($left == 0 && $right > 0) {
            return $b->fillFrom($a);
        }
        if ($this->hue !== 'longer' && $a->values === $b->values && $a->rgb == $b->rgb
            && $a->alpha === $b->alpha && $a->alpha !== 0.0) {
            return $a;
        }

        $total = $left + $right;
        $start = $total == 0 ? 0.5 : $left / $total;
        $end = $total == 0 ? 0.5 : $right / $total;
        // Premultiply each channel by opacity to keep transparent colors from darkening the mix. Interpolate
        // hue with the original percentages because hue is angular.
        $hueProgress = $end;
        $fromAlpha = $a->alpha ?? $b->alpha;
        $toAlpha = $b->alpha ?? $a->alpha;
        $alpha = $fromAlpha;
        if ($fromAlpha !== $toAlpha) {
            if (!$partial && $total > 0) {
                return null;
            }
            $start *= $fromAlpha;
            $end *= $toAlpha;
            $alpha = $start + $end;
            if ($alpha > 0) {
                $start /= $alpha;
                $end /= $alpha;
            }
        }

        $values = [];
        foreach ($a->values as $index => $from) {
            $to = $b->values[$index];
            if ($index === 2 && $this->hue !== null) {
                $values[] = $this->interpolateHue($from, $to, $hueProgress);
            } elseif ($alpha === 0.0 && ($from !== null || $to !== null)) {
                $values[] = 0;
            } elseif ($from === null || $to === null || $from === $to) {
                $values[] = $from ?? $to;
            } else {
                $values[] = $from * $start + $to * $end;
            }
        }

        return ColorCoordinates::from($space, $values, $alpha);
    }

    private function interpolateHue(?float $from, ?float $to, float $progress): ?float
    {
        // For a neutral color, use the other color's hue during interpolation.
        if ($from === null && $to === null) {
            return null;
        }
        $from ??= $to;
        $to ??= $from;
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
