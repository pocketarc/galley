<?php

declare(strict_types=1);

namespace PocketArc\Galley;

enum PageMarks: string
{
    case None = 'none';
    case Crop = 'crop';
    case Cross = 'cross';
    case CropCross = 'crop cross';

    private const float STRIP_PT = 18.0;

    public function automaticBleedPt(): float
    {
        return $this->hasCrop() ? 6.0 : 0.0;
    }

    public function stripPt(): float
    {
        return $this === self::None ? 0.0 : self::STRIP_PT;
    }

    private function hasCrop(): bool
    {
        return $this === self::Crop || $this === self::CropCross;
    }

    public function lines(float $width, float $height, float $bleed): iterable
    {
        if ($this === self::None) {
            return;
        }

        $offset = max(0.0, $bleed) + self::STRIP_PT / 2;
        foreach ([-$offset, $height + $offset] as $y) {
            foreach ($this->edge($width, $y) as $line) {
                yield $line;
            }
        }
        foreach ([-$offset, $width + $offset] as $x) {
            foreach ($this->edge($height, $x) as [$y1, $x1, $y2, $x2]) {
                yield [$x1, $y1, $x2, $y2];
            }
        }
    }

    private function edge(float $length, float $center): iterable
    {
        if ($this->hasCrop()) {
            yield [0.0, $center - 6, 0.0, $center + 6];
            yield [$length, $center - 6, $length, $center + 6];
        }
        if ($this === self::Cross || $this === self::CropCross) {
            $middle = $length / 2;
            $arm = min(5.0, $length / 4);
            yield [$middle - $arm, $center, $middle + $arm, $center];
            yield [$middle, $center - $arm, $middle, $center + $arm];
        }
    }
}
