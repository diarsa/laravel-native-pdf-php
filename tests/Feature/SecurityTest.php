<?php

namespace NativePdf\Tests\Feature;

use NativePdf\Exceptions\AssetDeniedException;
use NativePdf\Exceptions\InputTooLargeException;
use NativePdf\Exceptions\LimitExceededException;
use NativePdf\Facades\Pdf;
use NativePdf\Tests\PdfInspector;
use NativePdf\Tests\TestCase;

class SecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireBinary();
    }

    private function text(string $html): string
    {
        return (new PdfInspector(Pdf::loadHtml($html)->output()))->text();
    }

    public function test_path_traversal_in_link_href_is_not_loaded(): void
    {
        $text = $this->text('<link rel="stylesheet" href="../outside/secret.css"><p>body</p>');
        $this->assertStringNotContainsString('LEAKED-SECRET', $text);
        $this->assertStringContainsString('body', $text);
    }

    public function test_absolute_file_urls_and_import_outside_base_are_ignored(): void
    {
        $secret = realpath(__DIR__.'/../Fixtures/outside/secret.css');
        $text = $this->text("<style>@import url('file://{$secret}');</style><link rel=\"stylesheet\" href=\"file://{$secret}\"><p>ok</p>");
        $this->assertStringNotContainsString('LEAKED-SECRET', $text);
    }

    public function test_symlink_escaping_base_path_is_rejected(): void
    {
        $base = $this->work.'/base';
        mkdir($base);
        symlink(realpath(__DIR__.'/../Fixtures/outside'), $base.'/link');
        config()->set('native-pdf.assets.allowed_paths', [$base]);
        $this->refreshManager();
        $out = Pdf::loadHtml('<link rel="stylesheet" href="link/secret.css"><p>ok</p>')->basePath($base)->output();
        $this->assertStringNotContainsString('LEAKED-SECRET', (new PdfInspector($out))->text());
    }

    public function test_remote_resources_are_never_fetched(): void
    {
        // A listening socket that records connections.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server);
        $port = (int) substr((string) strrchr(stream_socket_get_name($server, false), ':'), 1);
        stream_set_blocking($server, false);

        $this->text("<link rel=\"stylesheet\" href=\"http://127.0.0.1:{$port}/x.css\"><img src=\"http://127.0.0.1:{$port}/x.png\"><style>@import 'http://127.0.0.1:{$port}/y.css';</style><p>ok</p>");

        $this->assertFalse(@stream_socket_accept($server, 0), 'renderer must not open network connections');
        fclose($server);
    }

    public function test_scripts_are_not_executed(): void
    {
        $text = $this->text('<p id="p">static</p><script>document.getElementById("p").textContent = "SCRIPT-RAN";</script>');
        $this->assertStringNotContainsString('SCRIPT-RAN', $text);
        $this->assertStringContainsString('static', $text);
    }

    public function test_svg_external_image_reference_does_not_read_files(): void
    {
        $secret = realpath(__DIR__.'/../Fixtures/outside/secret.txt');
        $out = Pdf::loadHtml("<svg xmlns=\"http://www.w3.org/2000/svg\" xmlns:xlink=\"http://www.w3.org/1999/xlink\" width=\"10\" height=\"10\"><image href=\"{$secret}\" width=\"10\" height=\"10\"/></svg><p>ok</p>")->output();
        $this->assertStringNotContainsString('TOP-SECRET-FILE', (new PdfInspector($out))->text());
    }

    public function test_stylesheet_and_font_outside_allowed_paths_are_refused(): void
    {
        $this->expectException(AssetDeniedException::class);
        Pdf::loadHtml('<p>x</p>')->stylesheet(__DIR__.'/../Fixtures/outside/secret.css')->output();
    }

    public function test_base_path_outside_allowed_paths_is_refused(): void
    {
        $this->expectException(AssetDeniedException::class);
        Pdf::loadHtml('<p>x</p>')->basePath(__DIR__.'/../Fixtures/outside')->output();
    }

    public function test_input_size_limit(): void
    {
        config()->set('native-pdf.limits.max_html_bytes', 1000);
        $this->refreshManager();
        $this->expectException(InputTooLargeException::class);
        Pdf::loadHtml(str_repeat('<p>x</p>', 1000))->output();
    }

    public function test_page_limit(): void
    {
        config()->set('native-pdf.limits.max_pages', 2);
        $this->refreshManager();
        $this->expectException(LimitExceededException::class);
        Pdf::loadHtml(str_repeat('<p style="break-after: page">x</p>', 5))->output();
    }

    public function test_huge_single_html_table_is_refused_instead_of_dropping_rows(): void
    {
        $this->expectException(LimitExceededException::class);
        $this->expectExceptionMessage('Pdf::table()');
        Pdf::loadHtml('<table>'.str_repeat('<tr><td>x</td></tr>', 32001).'</table>')->output();
    }

    public function test_failed_render_leaves_no_temp_files(): void
    {
        config()->set('native-pdf.limits.max_pages', 1);
        $this->refreshManager();
        try {
            Pdf::loadHtml('<p style="break-after: page">a</p><p>b</p>')->output();
            $this->fail('expected a limit exception');
        } catch (LimitExceededException) {
        }
        $this->assertSame([], glob($this->work.'/tmp/npdf-*') ?: []);
    }
}
