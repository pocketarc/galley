<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\PdfWriter;

final class ExternalLinkTest extends TestCase
{
    private const string PAGE = '@page{size:120px 60px;margin:0}';
    private const string LINK = '<a href="https://example.org/">Guide</a>';

    private static function render(string $body, string $css = ''): string
    {
        return Pdf::html('<style>'.self::PAGE.$css.'</style>'.$body, externalLinks: true)->output();
    }

    private static function address(string $url): string
    {
        return self::render('<a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'">Guide</a>');
    }

    public function testWebLinksAreInactiveByDefault(): void
    {
        $default = Pdf::html(self::LINK)->output();
        self::assertSame($default, Pdf::html(self::LINK, externalLinks: false)->output());
        self::assertSame($default, Pdf::html(self::LINK, internalLinks: true)->output());
        self::assertStringNotContainsString('/Annots', $default);
        self::assertStringNotContainsString(bin2hex('https://example.org/'), $default);
    }

    #[TestWith(['https://example.org'])]
    #[TestWith(['http://example.org:8080/guide?year=2026#fees'])]
    #[TestWith(['HTTPS://Example.ORG:443/Case'])]
    #[TestWith(['https://example.org./'])]
    #[TestWith(['https://xn--bcher-kva.example/%C3%A9'])]
    #[TestWith(['https://192.0.2.1/'])]
    #[TestWith(['https://[2001:db8::0001]/'])]
    #[TestWith(['https://[::ffff:192.0.2.9]:8080/'])]
    #[TestWith(['https://example.org?q=one%20two&lang=en'])]
    #[TestWith(['https://example.org/a$bc:@#!$&\'()*+,;=~_?-'])]
    #[TestWith(['https://example.org:65535/'])]
    #[TestWith(['https://example.org:0/'])]
    public function testAnAbsoluteWebAddressGetsAUriAction(string $url): void
    {
        $pdf = self::address($url);
        self::assertSame(1, preg_match('~(\d+) 0 obj\n<< /S /URI /URI <'.bin2hex($url).'> >>\nendobj~', $pdf, $action));
        self::assertStringContainsString("/Border [0 0 0] /A {$action[1]} 0 R /Contents <4775696465>", $pdf);
        self::assertStringNotContainsString('/Dest ', $pdf);
    }

    #[TestWith(['#top'])]
    #[TestWith(['/guide'])]
    #[TestWith(['//example.org/x'])]
    #[TestWith(['example.org'])]
    #[TestWith(['javascript:void(0)'])]
    #[TestWith(['file:///tmp/manual'])]
    #[TestWith(['data:text/plain,Hello'])]
    #[TestWith(['mailto:info@example.org'])]
    #[TestWith(['ftp://example.org'])]
    #[TestWith(['https://'])]
    #[TestWith(['https:///docs'])]
    #[TestWith(['https://u:p@example.org'])]
    #[TestWith(['https://example.org@other.example'])]
    #[TestWith(['https://example.org\\x'])]
    #[TestWith(['https://exam ple.org'])]
    #[TestWith(['https://example.org/a b'])]
    #[TestWith(['http://example.org:65536/a'])]
    #[TestWith(['https://example.org:___'])]
    #[TestWith(['https://example.org:'])]
    #[TestWith(['https://example.org/%xz'])]
    #[TestWith(['https://example.org/%1'])]
    #[TestWith(['https://example.org/a#b#c'])]
    #[TestWith(['https://example.org/Δ'])]
    #[TestWith(['https://bücher.example'])]
    #[TestWith(['https://example..org'])]
    #[TestWith(['https://-example.org'])]
    #[TestWith(['https://example-.org'])]
    #[TestWith(['https://example..'])]
    #[TestWith(['https://127.1'])]
    #[TestWith(['https://0177.0.0.1'])]
    #[TestWith(['https://2130706433'])]
    #[TestWith(['https://0x7f.0.0.1'])]
    #[TestWith(['https://0xFF'])]
    #[TestWith(['https://[::ffff:001.0.0.1]'])]
    #[TestWith(['https://[::gg]'])]
    #[TestWith(['https://[1.2.3.4]'])]
    #[TestWith(['https://[::1'])]
    #[TestWith(["https://example.org\n/path"])]
    #[TestWith(["https://example.org/\tpath"])]
    #[TestWith([' https://example.org/'])]
    #[TestWith(['https://example.org/<x>'])]
    #[TestWith(['https://example.org/abc|xyz'])]
    #[TestWith(['https://example.org/%'])]
    #[TestWith(['https://[:::]'])]
    #[TestWith(['https://999.0.0.1'])]
    #[TestWith(['https://256.256.1.0'])]
    public function testUnsupportedAddressesStayInactive(string $url): void
    {
        $pdf = self::address($url);
        self::assertStringNotContainsString('/Annots', $pdf);
        self::assertStringNotContainsString('/URI', $pdf);
        self::assertStringContainsString('<4775696465> Tj', $pdf);
    }

    public function testWebLinksAndInternalLinksAreIndependent(): void
    {
        $body = '<a href="#t">Fees</a>'.self::LINK.'<p id="t">Terms</p>';
        $external = Pdf::html($body, externalLinks: true)->output();
        $internal = Pdf::html($body, internalLinks: true)->output();
        $both = Pdf::html($body, internalLinks: true, namedDestinations: ['t'], externalLinks: true)->output();
        self::assertSame(1, substr_count($external, '/Subtype /Link'));
        self::assertStringNotContainsString('/Dest ', $external);
        self::assertSame(1, substr_count($internal, '/Subtype /Link'));
        self::assertStringNotContainsString('/URI', $internal);
        self::assertSame(2, substr_count($both, '/Subtype /Link'));
        self::assertSame(1, substr_count($both, '/Dest ['));
        self::assertSame(1, substr_count($both, '/S /URI'));
        self::assertStringContainsString('/Dests ', $both);
        self::assertDoesNotMatchRegularExpression('~/Subtype /Link .*(/Dest .* /A |/A .* /Dest )~', $both);
    }

    public function testAWebLinkHasAnAccessibleNameAndTaggedAnnotation(): void
    {
        $pdf = self::render('<a href="https://example.org/" aria-label="Other" aria-labelledby="title">Guide</a>'
            .'<span hidden id="title">Guide online</span>');
        self::assertSame(1, preg_match('~(\d+) 0 obj\n<'.bin2hex('Guide online').'>\nendobj~', $pdf, $label));
        self::assertStringContainsString("/Alt {$label[1]} 0 R /K [<< /Type /MCR", $pdf);
        self::assertStringContainsString("/Contents {$label[1]} 0 R /StructParent 1", $pdf);
        self::assertSame(1, preg_match('~/Annots \[(\d+) 0 R\]~', $pdf, $annot));
        self::assertMatchesRegularExpression("~/Type /OBJR /Pg \\d+ 0 R /Obj {$annot[1]} 0 R~", $pdf);
        self::assertStringNotContainsString(bin2hex('Other'), $pdf);
    }

    public function testWrappedLinksReuseTheActionAcrossPages(): void
    {
        $pdf = self::render('<a href="https://example.org/">ABCDEF</a>',
            '@page{size:30px 20px}body{overflow-wrap:anywhere}');
        self::assertSame(1, substr_count($pdf, '/S /Link '));
        self::assertSame(2, substr_count($pdf, '/Annots ['));
        self::assertSame(2, substr_count($pdf, '/Type /OBJR '));
        self::assertSame(2, substr_count($pdf, '/Rect [0.000000 0.000000 21.600000 15.000000]'));
        self::assertSame(1, preg_match_all('~(\d+) 0 obj\n<< /S /URI ~', $pdf, $action));
        self::assertSame(2, substr_count($pdf, '/A '.$action[1][0].' 0 R '));
        self::assertSame(1, substr_count($pdf, '<414243444546>'));
    }

    public function testSeparateAnchorsShareOnlyTheAddress(): void
    {
        $pdf = self::render(self::LINK.'<a href="https://example.org/" aria-label="Map of sites">Map</a>');
        self::assertSame(1, substr_count($pdf, '/S /URI '));
        self::assertSame(2, substr_count($pdf, '/S /Link '));
        self::assertSame(2, substr_count($pdf, '/Subtype /Link '));
        self::assertStringContainsString('/Contents <4775696465>', $pdf);
        self::assertStringContainsString('<'.bin2hex('Map of sites').'>', $pdf);
    }

    public function testClippingLimitsTheClickableArea(): void
    {
        $pdf = self::render('<p><a href="https://example.org/">ABCDEFG</a></p>',
            'p{white-space:nowrap;overflow:hidden;text-overflow:"..";width:40px}');
        self::assertStringContainsString('/Rect [0.000000 30.000000 30.000000 45.000000]', $pdf);
        self::assertStringContainsString('/Contents <41424344454647>', $pdf);
    }

    #[TestWith(['<div hidden>'.self::LINK.'</div>'])]
    #[TestWith(['<a href="https://example.org/"></a>'])]
    #[TestWith(['<p style="overflow:hidden;width:0;white-space:nowrap">'.self::LINK.'</p>'])]
    public function testHiddenAndEmptyLinksAddNoAction(string $body): void
    {
        $pdf = self::render($body);
        self::assertStringNotContainsString('/URI', $pdf);
        self::assertStringNotContainsString('/Annots', $pdf);
        self::assertStringNotContainsString(bin2hex('https://example.org/'), $pdf);
    }

    public function testHtmlEntitiesAreDecodedOnceAndPercentEscapesStayIntact(): void
    {
        $pdf = self::render('<a href="https://example.org/a(b)?a=%2520&amp;lang=en&amp;amp;f=1#fees">Guide</a>');
        $url = 'https://example.org/a(b)?a=%2520&lang=en&amp;f=1#fees';
        self::assertStringContainsString('/URI <'.bin2hex($url).'>', $pdf);
        self::assertStringNotContainsString($url, $pdf);
    }

    public function testTheAddressMustFitInAPdfString(): void
    {
        $url = str_pad('https://example.org/', PdfWriter::MAX_STRING_BYTES, 'x');
        self::assertStringContainsString('/URI <'.bin2hex($url).'>', self::address($url));
        self::assertStringNotContainsString('/URI', self::address($url.'x'));
    }

    public function testLinksSurvivePageNumberResolution(): void
    {
        $css = 'a::after{content:target-counter(url(#t),page)}p{break-before:page}';
        $pdf = self::render(self::LINK.'<p id="t">Terms</p>', $css);
        self::assertStringContainsString('/Contents <'.bin2hex('Guide2').'>', $pdf);
        self::assertSame(1, substr_count($pdf, '/S /URI '));
    }

    public function testTheHostMustFitTheDnsLengthLimits(): void
    {
        $label = str_repeat('a', 63);
        $host = str_repeat($label.'.', 3).str_repeat('b', 61);
        self::assertStringContainsString('/S /URI ', self::address('https://'.$host.'./'));
        self::assertStringNotContainsString('/URI', self::address('https://'.$host.'b/'));
        self::assertStringNotContainsString('/URI', self::address('https://'.$label.'b.example/'));
    }
}
