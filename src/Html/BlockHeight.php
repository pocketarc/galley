<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\Length;

final readonly class BlockHeight
{
    public int $topInset;
    public int $bottomInset;
    public ?int $height;
    public int $minimumHeight;
    public ?int $maximumHeight;
    public int $reservedHeight;

    public function __construct(array $style, ?int $containingHeight)
    {
        $borderBox = ($style['box-sizing'] ?? 'content-box') === 'border-box';
        $this->topInset = ($style['border-top-width'] ?? 0) + ($style['padding-top'] ?? 0);
        $this->bottomInset = ($style['border-bottom-width'] ?? 0) + ($style['padding-bottom'] ?? 0);
        $insets = $this->topInset + $this->bottomInset;
        $includedHeight = $borderBox ? $insets : 0;
        $heights = self::resolvedHeights($style, $containingHeight);
        $minimum = $heights[self::heightProperty($heights)];
        $maximum = $heights['max-height'];
        $this->minimumHeight = max(0, $minimum - $includedHeight);
        $this->maximumHeight = $maximum === null ? null : max($this->minimumHeight, $maximum - $includedHeight);
        // A block can grow with its content beyond its minimum height, so
        // Galley cannot use that minimum alone to resolve its children's percentage heights.
        $this->height = $heights['height'] === null ? null : $this->minimumHeight;
        $this->reservedHeight = $minimum > 0 && !$borderBox
            ? $minimum + $insets
            : $minimum;
    }

    public static function resolvedHeights(array $style, ?int $basis): array
    {
        return [
            'height' => self::resolveHeight($style['height'] ?? null, $basis),
            'min-height' => self::resolveHeight($style['min-height'] ?? null, $basis) ?? 0,
            'max-height' => self::resolveHeight($style['max-height'] ?? null, $basis),
        ];
    }

    public static function heightProperty(array $heights): string
    {
        $height = $heights['height'];
        $maximum = $heights['max-height'];
        if ($height === null || $heights['min-height'] > min($height, $maximum ?? $height)) {
            return 'min-height';
        }

        return $maximum !== null && $maximum < $height ? 'max-height' : 'height';
    }

    public static function bindingHeights(array $heights): array
    {
        $property = self::heightProperty($heights);
        if ($property === 'min-height') {
            return ['min-height' => $heights['min-height']];
        }

        return array_filter($heights, static fn (int|float|null $value) => $value !== null && $value == $heights[$property]);
    }

    private static function resolveHeight(int|Length|null $value, ?int $basis): ?int
    {
        if (!$value instanceof Length) {
            return $value;
        }
        if ($basis === null) {
            return null;
        }

        return $basis === 0 ? 0 : $value->resolve(percentOf: $basis);
    }
}
