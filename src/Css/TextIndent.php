<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class TextIndent
{
    private function __construct(
        public LengthSum $length,
        public bool $mayBeNegative,
        private bool $hanging,
        private bool $eachLine,
    ) {}

    public static function parse(string $value, bool $viewport = true): ?self
    {
        $length = null;
        $mayBeNegative = $hanging = $eachLine = false;
        $offset = 0;
        while ($offset < strlen($value)) {
            if (!preg_match('/\G(calc\([^()]*+\)|\S++)(?:\s++|\z)/', $value, $matches, 0, $offset)) {
                return null;
            }
            $offset += strlen($matches[0]);
            $token = $matches[1];
            if ($token === 'hanging' && !$hanging) {
                $hanging = true;
            } elseif ($token === 'each-line' && !$eachLine) {
                $eachLine = true;
            } elseif ($length === null) {
                $mayBeNegative = str_starts_with($token, '-') || str_starts_with($token, 'calc(');
                $length = LengthSum::parse($token, $viewport);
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
