<?php

namespace NativePdf\Tests\Feature;

use NativePdf\Exceptions\LimitExceededException;
use NativePdf\Facades\Pdf;
use NativePdf\Tests\PdfInspector;
use NativePdf\Tests\TestCase;

class HtmlRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireBinary();
    }

    private function invoice(): array
    {
        return [
            'number' => 'INV-2026-0042',
            'customer' => 'PT Contoh Ünïcødé',
            'items' => [['name' => 'Consulting', 'amount' => '1,000.00'], ['name' => 'Support', 'amount' => '250.00']],
            'total' => 'EUR 1,250.00',
        ];
    }

    public function test_blade_view_renders_to_file_with_linked_css_and_margin_boxes(): void
    {
        $path = $this->work.'/invoice.pdf';
        $result = Pdf::loadView('invoice', ['invoice' => $this->invoice()])->setPaper('a4')->save($path);

        $this->assertFileExists($path);
        $this->assertSame(1, $result->pages);
        $this->assertSame(filesize($path), $result->bytes);
        $this->assertGreaterThan(0, $result->nativePeakRssBytes);

        $pdf = PdfInspector::file($path);
        $this->assertTrue($pdf->isPdf());
        $text = $pdf->text();
        $this->assertStringContainsString('INV-2026-0042', $text);
        $this->assertStringContainsString('PT Contoh Ünïcødé', $text);
        $this->assertStringContainsString('LINKED-CSS-OK', $text, 'linked stylesheet inside base path is applied');
        $this->assertStringContainsString('Page 1 of 1', $text, '@page margin box with counter(page)/counter(pages)');
    }

    public function test_page_breaks_landscape_and_metadata(): void
    {
        $html = '<p>one</p><p style="break-before: page">two</p><p style="page-break-before: always">three</p>';
        $path = $this->work.'/breaks.pdf';
        $result = Pdf::loadHtml($html)->setPaper('a4', 'landscape')->title('Quarterly "report"; $(rm -rf /)')->save($path);

        $this->assertSame(3, $result->pages);
        $pdf = PdfInspector::file($path);
        $this->assertSame(3, $pdf->pageCount());
        $raw = (string) file_get_contents($path);
        $this->assertStringContainsString('/Title (Quarterly "report"; $(rm -rf /))', $raw, 'arguments are passed verbatim, never through a shell');
        $this->assertMatchesRegularExpression('#/MediaBox\s*\[\s*0\s+0\s+841\.8\d*\s+595\.2\d*#', $raw);
    }

    public function test_repeating_table_headers_and_all_rows_present(): void
    {
        $rows = '';
        for ($i = 1; $i <= 300; $i++) {
            $rows .= sprintf('<tr><td>ROW-%05d</td><td>value %d</td></tr>', $i, $i);
        }
        $html = "<table><thead><tr><th>HEADCELL</th><th>Value</th></tr></thead><tbody>{$rows}</tbody></table>";
        $path = $this->work.'/rows.pdf';
        $result = Pdf::loadHtml($html)->save($path);

        $this->assertGreaterThan(1, $result->pages);
        $pages = PdfInspector::file($path)->pageTexts();
        foreach ($pages as $n => $text) {
            $this->assertStringContainsString('HEADCELL', $text, 'header repeated on page '.($n + 1));
        }
        preg_match_all('/ROW-(\d{5})/', implode("\n", $pages), $m);
        $this->assertCount(300, $m[1], 'no row missing or duplicated');
        $this->assertCount(300, array_unique($m[1]));
    }

    public function test_generic_and_unknown_font_families_still_draw_text(): void
    {
        foreach (['sans-serif', 'serif', 'monospace', 'Arial', 'DejaVu Sans'] as $family) {
            $out = Pdf::loadHtml("<p style=\"font-family: {$family}\">Visible text Ünï</p>")->output();
            $this->assertStringContainsString('Visible text Ünï', (new PdfInspector($out))->text(), "font-family: {$family}");
        }
    }

    public function test_custom_font_from_allowed_directory(): void
    {
        $font = realpath(__DIR__.'/../Fixtures/assets/TestFont-Bold.ttf');
        $out = Pdf::loadHtml('<p style="font-family: \'Noto Sans\'">Custom font</p>')->font($font)->output();
        $this->assertStringContainsString('Custom font', (new PdfInspector($out))->text());
    }

    public function test_local_app_url_and_data_uri_images_render(): void
    {
        config()->set('native-pdf.assets.local_url_prefixes', ['https://app.test']);
        $this->refreshManager();
        $png = base64_encode((string) file_get_contents(__DIR__.'/../Fixtures/assets/img/logo.png'));
        foreach (['img/logo.png', '/img/logo.png', 'https://app.test/img/logo.png', 'data:image/png;base64,'.$png] as $src) {
            $out = Pdf::loadHtml('<img src="'.$src.'" width="20" height="20"><p>img</p>')->output();
            $this->assertMatchesRegularExpression('#/Subtype\s*/Image#', $out, "image {$src} embedded");
        }
        $css = Pdf::loadHtml('<div style="width:20px;height:20px;background-image:url(img/logo.png)"></div>')->output();
        $this->assertMatchesRegularExpression('#/Subtype\s*/Image#', $css, 'CSS url() image embedded');
    }

    public function test_missing_and_remote_images_are_reported_as_warnings(): void
    {
        $result = Pdf::loadHtml('<img src="img/missing.png"><img src="https://cdn.example/x.png"><p>x</p>')->save($this->work.'/w.pdf');
        $joined = implode("\n", $result->warnings);
        $this->assertStringContainsString('img/missing.png', $joined);
        $this->assertStringContainsString('remote resource not loaded', $joined);
    }

    public function test_font_face_is_reported_with_actionable_warning(): void
    {
        $result = Pdf::loadHtml('<style>@font-face{font-family:X;src:url("TestFont-Bold.ttf") format("truetype")}p{font-family:X}</style><p>text</p>')
            ->save($this->work.'/f.pdf');
        $joined = implode("\n", $result->warnings);
        $this->assertStringContainsString('@font-face is not supported', $joined);
        $this->assertStringContainsString('fonts.directories', $joined);
        $this->assertStringNotContainsString('image', strtolower($joined), 'font must not be treated as an image');
        $this->assertStringContainsString('text', PdfInspector::file($this->work.'/f.pdf')->text(), 'falls back to the default font');
    }

    public function test_image_dimension_bomb_is_rejected_before_decoding(): void
    {
        // Valid PNG header claiming 100000 x 100000 px; the body is never decoded.
        $ihdr = 'IHDR'.pack('NNCCCCC', 100000, 100000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));
        $this->expectException(LimitExceededException::class);
        $this->expectExceptionMessage('pixel limit');
        Pdf::loadHtml('<img src="data:image/png;base64,'.base64_encode($png).'">')->output();
    }

    public function test_inline_svg_renders(): void
    {
        $out = Pdf::loadHtml('<svg width="100" height="50" xmlns="http://www.w3.org/2000/svg"><rect width="100" height="50" fill="#1f3a5f"/></svg><p>svg</p>')->output();
        $this->assertTrue((new PdfInspector($out))->isPdf());
        $this->assertStringContainsString('svg', (new PdfInspector($out))->text());
    }
}
