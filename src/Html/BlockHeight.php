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
        $height = self::resolveHeight($style['height'] ?? null, $containingHeight);
        $minimum = self::resolveHeight($style['min-height'] ?? null, $containingHeight) ?? 0;
        $maximum = self::resolveHeight($style['max-height'] ?? null, $containingHeight);
        if ($height !== null) {
            $minimum = max($minimum, min($height, $maximum ?? $height));
        }
        $this->minimumHeight = max(0, $minimum - $includedHeight);
        $this->maximumHeight = $maximum === null ? null : max($this->minimumHeight, $maximum - $includedHeight);
        // A block can grow with its content beyond its minimum height, so
        // Galley cannot use that minimum alone to resolve its children's percentage heights.
        $this->height = $height === null ? null : $this->minimumHeight;
        $this->reservedHeight = $minimum > 0 && !$borderBox
            ? $minimum + $insets
            : $minimum;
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
