<?php

namespace NativePdf\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use NativePdf\Facades\Pdf;
use NativePdf\Tests\PdfInspector;
use NativePdf\Tests\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutputMethodsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireBinary();
    }

    public function test_download_returns_file_response_and_deletes_after_send(): void
    {
        $response = Pdf::loadHtml('<p>dl</p>')->download('Invoice Ä.pdf');
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''Invoice%20%C3%84.pdf", (string) $response->headers->get('Content-Disposition'));
        $file = $response->getFile()->getPathname();
        $this->assertFileExists($file);

        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();
        $this->assertStringStartsWith('%PDF-', $body);
        $this->assertFileDoesNotExist($file, 'temp file removed after sending');
    }

    public function test_inline_and_responsable(): void
    {
        $response = Pdf::loadHtml('<p>in</p>')->inline('a.pdf');
        $this->assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        @unlink($response->getFile()->getPathname());

        $this->app['router']->get('/pdf', fn () => Pdf::loadHtml('<p>route</p>'));
        $this->get('/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_stream_writes_chunks_and_cleans_up(): void
    {
        $response = Pdf::loadHtml('<p>stream</p>')->stream('s.pdf');
        $this->assertInstanceOf(StreamedResponse::class, $response);
        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();
        $this->assertStringContainsString('stream', (new PdfInspector($body))->text());
        $this->assertSame((string) strlen($body), $response->headers->get('Content-Length'));
        $this->assertSame([], glob($this->work.'/tmp/npdf-*.pdf') ?: []);
    }

    public function test_output_returns_bytes(): void
    {
        $bytes = Pdf::loadHtml('<p>bytes</p>')->output();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame([], glob($this->work.'/tmp/npdf-*.pdf') ?: []);
    }

    public function test_save_to_storage_disk(): void
    {
        Storage::fake('s3');
        $result = Pdf::loadHtml('<p>disk</p>')->disk('s3')->save('reports/monthly.pdf');
        Storage::disk('s3')->assertExists('reports/monthly.pdf');
        $this->assertSame('reports/monthly.pdf', $result->path);
        $this->assertStringStartsWith('%PDF-', (string) Storage::disk('s3')->get('reports/monthly.pdf'));
        $this->assertSame([], glob($this->work.'/tmp/npdf-*.pdf') ?: []);
    }

    public function test_table_save_to_disk(): void
    {
        Storage::fake('reports');
        Pdf::table()->columns(['A'])->rows([['1'], ['2']])->save('t.pdf', 'reports');
        Storage::disk('reports')->assertExists('t.pdf');
    }

    public function test_save_creates_directories(): void
    {
        $path = $this->work.'/deep/nested/out.pdf';
        Pdf::loadHtml('<p>x</p>')->save($path);
        $this->assertFileExists($path);
    }

    public function test_dompdf_style_paper_array(): void
    {
        $path = $this->work.'/custom.pdf';
        Pdf::loadHtml('<p>x</p>')->setPaper([0, 0, 288, 432])->save($path); // 4x6in in points
        $this->assertMatchesRegularExpression('#/MediaBox\s*\[\s*0\s+0\s+28[78](\.\d+)?\s+43[12](\.\d+)?\s*\]#', (string) file_get_contents($path));
    }
}
