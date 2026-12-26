<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class TextIndent
{
    private function __construct(
        public Length $length,
        public bool $negative,
        private bool $hanging,
        private bool $eachLine,
    ) {}

    public static function parse(string $value, bool $viewport = true): ?self
    {
        $length = null;
        $negative = $hanging = $eachLine = false;
        foreach (preg_split('/\s+/', $value, 4) as $token) {
            if ($token === 'hanging' && !$hanging) {
                $hanging = true;
            } elseif ($token === 'each-line' && !$eachLine) {
                $eachLine = true;
            } elseif ($length === null) {
                $negative = str_starts_with($token, '-');
                $number = $negative || str_starts_with($token, '+') ? substr($token, 1) : $token;
                $length = Length::parse($number, percentage: true, viewport: $viewport);
                if ($length === null) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return $length === null ? null : new self($length, $negative, $hanging, $eachLine);
    }

    public function offsets(int $pixels, bool $firstInBlock, bool $continuation): array
    {
        $indent = $this->negative ? -$pixels : $pixels;
        $start = $firstInBlock || ($this->eachLine && !$continuation);

        return [$start !== $this->hanging ? $indent : 0, $this->hanging ? $indent : 0];
    }
}
