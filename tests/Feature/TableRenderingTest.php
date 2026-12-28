<?php

namespace NativePdf\Tests\Feature;

use Generator;
use Illuminate\Support\LazyCollection;
use NativePdf\Exceptions\AssetDeniedException;
use NativePdf\Exceptions\InvalidInputException;
use NativePdf\Exceptions\LimitExceededException;
use NativePdf\Exceptions\RenderCancelledException;
use NativePdf\Exceptions\RenderTimeoutException;
use NativePdf\Facades\Pdf;
use NativePdf\Table\TableRow;
use NativePdf\TablePdf;
use NativePdf\Tests\PdfInspector;
use NativePdf\Tests\TestCase;

class TableRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireBinary();
    }

    /** @return Generator<int, array<int, string>> */
    private function rows(int $n): Generator
    {
        for ($i = 1; $i <= $n; $i++) {
            yield [sprintf('INV-%07d', $i), "Customer {$i} Ünïcødé", number_format($i * 1.5, 2, '.', ''), $i % 2 ? 'paid' : 'open'];
        }
    }

    private function table(): TablePdf
    {
        return Pdf::table()->columns([
            'Invoice Number',
            ['label' => 'Customer', 'width' => 2],
            ['label' => 'Amount', 'align' => 'right'],
            'Status',
        ]);
    }

    public function test_every_row_appears_exactly_once_with_repeated_headers(): void
    {
        $path = $this->work.'/report.pdf';
        $result = $this->table()
            ->title('Invoice report')
            ->footer(right: 'Page {page}')
            ->rows($this->rows(2500))
            ->setPaper('a4', 'landscape')
            ->repeatTableHeader()
            ->save($path);

        $this->assertSame(2500, $result->rows);
        $pages = PdfInspector::file($path)->pageTexts();
        $this->assertSame($result->pages, count($pages));
        $this->assertGreaterThan(30, count($pages));

        preg_match_all('/INV-(\d{7})/', implode("\n", $pages), $m);
        $ids = array_map('intval', $m[1]);
        $this->assertCount(2500, $ids, 'no missing or duplicated rows');
        $this->assertSame(range(1, 2500), $ids, 'rows keep their order');
        foreach ($pages as $i => $text) {
            $this->assertStringContainsString('Invoice Number', $text, 'header on page '.($i + 1));
            $this->assertStringContainsString('Page '.($i + 1), $text);
        }
        $this->assertStringContainsString('Invoice report', $pages[0]);
    }

    public function test_lazy_collection_and_keyed_rows(): void
    {
        $rows = LazyCollection::make(function () {
            for ($i = 1; $i <= 50; $i++) {
                yield (object) ['status' => 'ok', 'number' => "N{$i}", 'amount' => $i];
            }
        });
        $out = Pdf::table()
            ->columns(['number' => 'Number', 'amount' => ['label' => 'Amount', 'align' => 'right'], 'status' => 'Status'])
            ->rows($rows)
            ->output();
        $text = (new PdfInspector($out))->text();
        $this->assertMatchesRegularExpression('/N50\s*50\s*ok/', $text, 'values are picked by key, in column order');
    }

    public function test_sections_styled_rows_and_page_breaks(): void
    {
        $rows = (function () {
            yield TableRow::section('Region EMEA');
            yield ['a', 'b'];
            yield TableRow::styled(['Subtotal', '10'], bold: true, background: '#eeeeee');
            yield TableRow::pageBreak();
            yield TableRow::section('Region APAC');
            yield ['c', 'd'];
        })();
        $path = $this->work.'/sections.pdf';
        $result = Pdf::table()->columns(['X', 'Y'])->rows($rows)->save($path);

        $this->assertSame(2, $result->pages);
        $this->assertSame(3, $result->rows);
        $pages = PdfInspector::file($path)->pageTexts();
        $this->assertStringContainsString('Region EMEA', $pages[0]);
        $this->assertStringContainsString('Subtotal', $pages[0]);
        $this->assertStringContainsString('Region APAC', $pages[1]);
    }

    public function test_empty_dataset_renders_header_only(): void
    {
        $path = $this->work.'/empty.pdf';
        $result = $this->table()->rows([])->save($path);
        $this->assertSame(1, $result->pages);
        $this->assertSame(0, $result->rows);
        $this->assertStringContainsString('Invoice Number', PdfInspector::file($path)->text());
    }

    public function test_long_cells_wrap_instead_of_overflowing(): void
    {
        $long = str_repeat('wrapping words ', 40).'ENDMARK';
        $out = Pdf::table()->columns(['Text', 'N'])->rows([[$long, '1']])->output();
        $text = (new PdfInspector($out))->text();
        $this->assertStringContainsString('ENDMARK', $text);
        $this->assertGreaterThan(3, substr_count($text, 'wrapping'));
    }

    public function test_column_count_mismatch_reports_row(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Row 2 has 1 cells');
        Pdf::table()->columns(['A', 'B'])->rows([['1', '2'], ['only one']])->output();
    }

    public function test_invalid_utf8_reports_row(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Row 2');
        Pdf::table()->columns(['A'])->rows([['ok'], ["\xB1\x31"]])->output();
    }

    public function test_unsupported_cell_values_are_rejected(): void
    {
        $this->expectException(InvalidInputException::class);
        Pdf::table()->columns(['A'])->rows([[['nested']]])->output();
    }

    public function test_page_limit_stops_streaming_early(): void
    {
        config()->set('native-pdf.limits.max_pages', 3);
        $this->refreshManager();
        $consumed = 0;
        $rows = (function () use (&$consumed) {
            for ($i = 0; $i < 1_000_000; $i++) {
                $consumed++;
                yield [(string) $i];
            }
        })();
        try {
            Pdf::table()->columns(['A'])->rows($rows)->output();
            $this->fail('expected LimitExceededException');
        } catch (LimitExceededException $e) {
            $this->assertStringContainsString('max-pages=3', $e->getMessage());
        }
        $this->assertLessThan(1_000_000, $consumed, 'producer stops once the renderer gives up');
    }

    public function test_cancellation_kills_the_render(): void
    {
        $n = 0;
        $rows = (function () use (&$n) {
            while (true) {
                $n++;
                yield [(string) $n];
            }
        })();
        $this->expectException(RenderCancelledException::class);
        Pdf::table()->columns(['A'])->rows($rows)->cancelWhen(function () use (&$n) {
            return $n > 5000;
        })->output();
    }

    public function test_timeout_kills_a_stalled_render(): void
    {
        config()->set('native-pdf.timeout', 1);
        $this->refreshManager();
        $rows = (function () {
            yield ['1'];
            sleep(3);
            yield ['2'];
        })();
        $start = microtime(true);
        try {
            Pdf::table()->columns(['A'])->rows($rows)->output();
            $this->fail('expected timeout');
        } catch (RenderTimeoutException) {
            $this->assertLessThan(10, microtime(true) - $start);
        }
    }

    public function test_php_memory_stays_flat_while_streaming(): void
    {
        $peak = function (int $rows): int {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $this->table()->rows($this->rows($rows))->save($this->work.'/m'.$rows.'.pdf');

            return memory_get_peak_usage() - $base;
        };
        $small = $peak(500);
        $large = $peak(40_000);
        // 80x more rows must not need meaningfully more PHP memory.
        $this->assertLessThan($small + 2 * 1024 * 1024, $large, sprintf('small=%d large=%d', $small, $large));
    }

    public function test_html_letterhead_before_and_image_after_the_table(): void
    {
        $letterhead = Pdf::loadHtml('<div style="font-size:14pt;text-align:center">KOP SURAT UJI</div>')
            ->setPaper([277, 20])
            ->margins(0);
        $path = $this->work.'/blocks.pdf';
        $result = $this->table()
            ->before($letterhead)
            ->after(realpath(__DIR__.'/../Fixtures/assets/img/logo.png'), widthMm: 40, align: 'right')
            ->title('Invoice report')
            ->rows($this->rows(120))
            ->setPaper('a4', 'landscape')
            ->save($path);

        $this->assertSame(120, $result->rows);
        $pdf = PdfInspector::file($path);
        $pages = $pdf->pageTexts();
        $this->assertStringContainsString('KOP SURAT UJI', $pages[0], 'the letterhead is on page 1');
        $this->assertStringContainsString('Invoice report', $pages[0], 'the title follows it');
        $this->assertSame(1, substr_count($pdf->text(), 'KOP SURAT UJI'), 'only on page 1');
        preg_match_all('/INV-(\d{7})/', implode("\n", $pages), $m);
        $this->assertSame(range(1, 120), array_map('intval', $m[1]));
        $this->assertSame(1, preg_match_all('#/Subtype\s*/Image#', (string) file_get_contents($path)), 'the image after the table');
        $this->assertSame([], glob($this->work.'/tmp/*') ?: [], 'the rendered letterhead is removed');
    }

    public function test_warnings_of_an_html_block_are_reported(): void
    {
        $result = $this->table()
            ->before(Pdf::loadHtml('<img src="https://example.com/logo.png">')->setPaper([277, 20])->margins(0))
            ->rows($this->rows(1))
            ->render();
        @unlink($result->path);

        $this->assertNotEmpty(array_filter($result->warnings, fn ($w) => str_starts_with($w, 'before block 1: ') && str_contains($w, 'example.com')));
    }

    public function test_block_too_tall_for_page_one_is_refused(): void
    {
        $this->expectException(LimitExceededException::class);
        $this->table()
            ->before(Pdf::loadHtml('<p>x</p>')->setPaper('a4', 'portrait')->margins(0))
            ->rows($this->rows(1))
            ->setPaper('a4', 'landscape')
            ->output();
    }

    public function test_block_outside_allowed_paths_is_refused(): void
    {
        $this->expectException(AssetDeniedException::class);
        $this->table()->before(__FILE__);
    }
}
