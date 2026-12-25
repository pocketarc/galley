<?php

declare(strict_types=1);

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Proof\Reftest;

require dirname(__DIR__).'/vendor/autoload.php';

$suites = [
    'Local fixtures' => ['fixtures/*-print.html', Font::Courier, null],
    'Helvetica fixtures' => ['fixtures/helvetica/*-print.html', Font::Helvetica, null],
    'Web Platform Tests' => ['wpt/css/css-page/*-print.html', Font::TimesRoman, null],
    'CSS Color Web Platform Tests' => ['wpt/css/css-color/*-[0-9][0-9][0-9].html', Font::TimesRoman, new Paper(480, 384, 48)],
    'CSS Text Web Platform Tests' => ['wpt/css/css-text/text-align/*-[0-9][0-9][0-9].html', Font::TimesRoman, null],
    'CSS Logical Properties Web Platform Tests' => [
        'wpt/css/css-logical/cascading-[0-9][0-9][0-9].html', Font::TimesRoman, null,
    ],
    'HTML Web Platform Tests' => [
        'wpt/html/editing/the-hidden-attribute/hidden-1[a-z].html', Font::TimesRoman, null,
    ],
    'Web Platform Test inputs with local references' => ['wpt/with-local-references/*/*-print.html', Font::TimesRoman, null],
    'CSS Text Web Platform Test inputs with local references' => [
        'wpt/with-local-references/text-align/*-[0-9][0-9][0-9].html', Font::TimesRoman, null,
    ],
];

$passed = 0;
$failed = 0;
foreach ($suites as $name => [$pattern, $font, $paper]) {
    $tests = glob(__DIR__.'/'.$pattern);
    if (!$tests) {
        fwrite(STDERR, "No tests matched the file pattern \"proof/{$pattern}\".\n");
        exit(1);
    }

    printf("%s\n", $name);
    foreach ($tests as $path) {
        try {
            Reftest::run($path, $font, $paper);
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
