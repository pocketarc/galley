<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class TextIndent
{
    private function __construct(
        public LengthCalculation $length,
        public bool $mayBeNegative,
        private bool $hanging,
        private bool $eachLine,
    ) {}

    public static function parse(string $value, bool $viewport = true): ?self
    {
        $length = null;
        $mayBeNegative = $hanging = $eachLine = false;
        $tokens = Tokenizer::components($value, 3);
        if ($tokens === null) {
            return null;
        }
        foreach ($tokens as $token) {
            if ($token === 'hanging' && !$hanging) {
                $hanging = true;
            } elseif ($token === 'each-line' && !$eachLine) {
                $eachLine = true;
            } elseif ($length === null) {
                $mayBeNegative = str_starts_with($token, '-') || str_contains($token, '(');
                $length = LengthComparison::parse($token, $viewport);
                if ($length === null) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return $length === null ? null : new self($length, $mayBeNegative, $hanging, $eachLine);
    }

    public function offsets(int $indent, bool $firstInBlock, bool $continuation): array
    {
        $start = $firstInBlock || ($this->eachLine && !$continuation);

        return [$start !== $this->hanging ? $indent : 0, $this->hanging ? $indent : 0];
    }
}
