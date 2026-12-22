<?php

declare(strict_types=1);

use PocketArc\Galley\Font;
use PocketArc\Galley\Proof\Reftest;

require dirname(__DIR__).'/vendor/autoload.php';

$suites = [
    'Local fixtures' => ['fixtures', Font::Courier],
    'Web Platform Tests' => ['wpt/css/css-page', Font::TimesRoman],
    'Web Platform Test inputs with local references' => ['wpt/with-local-references/margin-boxes', Font::TimesRoman],
];

$passed = 0;
$failed = 0;
foreach ($suites as $name => [$directory, $font]) {
    $tests = glob(__DIR__.'/'.$directory.'/*-print.html');
    if (!$tests) {
        fwrite(STDERR, "No print tests found in proof/{$directory}/.\n");
        exit(1);
    }

    printf("%s\n", $name);
    foreach ($tests as $path) {
        try {
            Reftest::run($path, $font);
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
