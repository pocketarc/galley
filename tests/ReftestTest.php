<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Proof\Reftest;
use RuntimeException;

final class ReftestTest extends TestCase
{
    #[DataProvider('failedComparisons')]
    public function testFailedComparisonsAreReported(array $actual, array $expected, bool $mustMatch, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        Reftest::compare($actual, $expected, $mustMatch);
    }

    public static function failedComparisons(): iterable
    {
        yield [['first', 'second'], ['first', 'other'], true, 'The first difference is on page 2.'];
        yield [['first'], ['first', null], true, 'The page counts differ: 1 and 2.'];
        yield [['first'], ['first'], false, 'The documents match, but the test specifies rel="mismatch".'];
        yield [[null], [null], true, 'Both documents are blank.'];
        yield [[null, null], [null], false, 'Both documents are blank.'];
    }
}
