<?php

declare(strict_types=1);

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\Proof\Options;
use PocketArc\Galley\Proof\Reftest;

require dirname(__DIR__).'/vendor/autoload.php';

$arguments = isset($argv) ? array_slice($argv, 1) : null;
$options = Options::parse($arguments);
if ($options === null) {
    fwrite(STDERR, "Usage: php proof/run.php [--ghostscript] [--compress]\n");
    exit(2);
}
if ($options->checkCompression && !function_exists('gzcompress')) {
    fwrite(STDERR, "The --compress option requires PHP's zlib extension and the gzcompress() function.\n");
    exit(1);
}
$rasterizer = $options->rasterizer;

try {
    $samples = [];
    foreach (Font::cases() as $face) {
        // Different advance widths can shift a second glyph even when the outlines match.
        $pdf = Pdf::html('<html style="font-size:48px">W', new Paper(96, 96, 8), $face);
        $samples[$face->value] = $rasterizer->pages($pdf->output(), $pdf->papers)[0]['digest'];
    }
    foreach (Reftest::matchingFonts($samples) as $group) {
        fprintf(STDERR, "[Warning] %s rendered identical images of 'W' for %s. Changes in font weight or style may go undetected.\n",
            $rasterizer->value, implode(', ', $group));
    }
} catch (Throwable $error) {
    fprintf(STDERR, "FAIL %s: %s\n", $rasterizer->value, $error->getMessage());
    exit(1);
}

$suites = [
    'Local fixtures' => ['fixtures/*-print.html', Font::Courier, null],
    'A4 media queries' => [
        'fixtures/a4/*-print.html', Font::Courier, Pdf::html('<style>@page{size:A4;margin:0}</style>')->paper,
    ],
    'Helvetica fixtures' => ['fixtures/helvetica/*-print.html', Font::Helvetica, null],
    'Web Platform Tests' => [
        [
            'wpt/css/css-page/*-print.html',
            'wpt/css/css-page/*-print.tentative.html',
            'wpt/css/css-page/margin-boxes/*-print.tentative.html',
        ],
        Font::TimesRoman,
        null,
    ],
    'CSS Generated Content Web Platform Tests' => ['wpt/css/css-content/quotes-003.html', Font::TimesRoman, null],
    'CSS Lists and Counters Web Platform Tests' => [
        'wpt/css/css-lists/counters-scope-[0-9][0-9][0-9].html', Font::TimesRoman, null,
    ],
    'Web Platform Tests for reversed counters' => [
        'wpt/css/css-lists/counter-reset-reversed-*list-item*.html', Font::TimesRoman, null,
    ],
    'Web Platform Tests for CSS Values and Units' => ['wpt/css/css-values/*-print.html', Font::TimesRoman, null],
    'CSS Conditional Rules Web Platform Tests' => [
        'wpt/css/css-conditional/at-supports-[0-9][0-9][0-9].html', Font::TimesRoman, null,
    ],
    'Web Platform Tests for selector queries' => [
        'wpt/css/css-conditional/at-supports-selector-*[0-9s].html', Font::TimesRoman, new Paper(480, 960, 48),
    ],
    'CSS Custom Properties Web Platform Tests' => [
        [
            'wpt/css/css-variables/variable-declaration-[0-9][0-9].html',
            'wpt/css/css-variables/variable-reference-[0-9][0-9].html',
        ],
        Font::TimesRoman,
        null,
    ],
    'CSS Color Web Platform Tests' => [
        [
            'wpt/css/css-color/*-[0-9][0-9][0-9].html',
            'wpt/css/css-color/lab-l-over-100-[12].html',
            'wpt/css/css-color/light-dark-currentcolor.html',
            'wpt/css/css-color/light-dark-inheritance.html',
            'wpt/css/css-color/color-mix-currentcolor-nested-for-color-property.html',
            'wpt/css/css-color/color-mix-percents-01.html',
        ],
        Font::TimesRoman,
        new Paper(480, 384, 48),
    ],
    'CSS Text Decoration Web Platform Tests' => [
        [
            'wpt/css/css-text-decor/text-underline-offset-decorating-element.html',
            'wpt/css/css-text-decor/text-decoration-line-*-error-color-001.html',
        ],
        Font::TimesRoman,
        null,
    ],
    'CSS Text Web Platform Tests' => ['wpt/css/css-text/text-align/*-[0-9][0-9][0-9].html', Font::TimesRoman, null],
    'CSS Logical Properties Web Platform Tests' => [
        'wpt/css/css-logical/cascading-[0-9][0-9][0-9].html', Font::TimesRoman, null,
    ],
    // Case 013 deliberately uses an invalid selector.
    'CSS Selectors Web Platform Tests' => [
        'wpt/css/selectors/selectors-4/lang-0[01][01579].html', Font::TimesRoman, null,
    ],
    'Web Platform Test for CSS direction selectors' => [
        'wpt/css/selectors/dir-selector-white-space-001.html', Font::TimesRoman, new Paper(480, 480, 48),
    ],
    'CSS Media Queries Web Platform Tests' => [
        'wpt/css/mediaqueries/scripting-print-noscript.html', Font::TimesRoman, null,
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
foreach ($suites as $name => [$patterns, $font, $paper]) {
    $tests = [];
    foreach (is_array($patterns) ? $patterns : [$patterns] as $pattern) {
        $matches = glob(__DIR__.'/'.$pattern);
        if (!$matches) {
            fwrite(STDERR, "No tests matched the file pattern \"proof/{$pattern}\".\n");
            exit(1);
        }
        array_push($tests, ...$matches);
    }

    printf("%s\n", $name);
    foreach ($tests as $path) {
        try {
            Reftest::run($path, $font, $paper, $rasterizer, $options->checkCompression);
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
