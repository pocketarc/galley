<?php

declare(strict_types=1);

use PocketArc\Galley\Proof\Reftest;

require dirname(__DIR__).'/vendor/autoload.php';

$suites = [
    'Local fixtures' => 'fixtures',
    'Web Platform Tests' => 'wpt/css/css-page',
];

$passed = 0;
$failed = 0;
foreach ($suites as $name => $directory) {
    $tests = glob(__DIR__.'/'.$directory.'/*-print.html');
    if (!$tests) {
        fwrite(STDERR, "No print tests found in proof/{$directory}/.\n");
        exit(1);
    }

    printf("%s\n", $name);
    foreach ($tests as $path) {
        try {
            Reftest::run($path);
            printf("PASS %s\n", basename($path));
            $passed++;
        } catch (Throwable $error) {
            fprintf(STDERR, "FAIL %s: %s\n", basename($path), $error->getMessage());
            $failed++;
        }
    }
}

printf("%d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
