<?php

namespace NativePdf\Commands;

use Dompdf\Dompdf;
use Generator;
use Illuminate\Console\Command;
use NativePdf\PdfManager;
use NativePdf\Support\TemporaryFiles;
use Throwable;

/**
 * Measures this installation. Numbers are produced on the machine running the
 * command; nothing is estimated. The full cross-engine suite lives in
 * benchmarks/ in the package repository.
 */
class BenchmarkCommand extends Command
{
    protected $signature = 'native-pdf:benchmark
        {--pages=1,10,100 : Comma-separated approximate page counts}
        {--modes=html,table : html, table, or both}
        {--dompdf : Also render the HTML documents with dompdf/dompdf (if installed)}
        {--json : Print machine-readable results}';

    protected $description = 'Benchmark PDF generation time and memory on this machine';

    private const ROWS_PER_PAGE = 40;

    public function handle(PdfManager $pdf, TemporaryFiles $temp): int
    {
        $pagesOption = $this->option('pages');
        $modesOption = $this->option('modes');
        $pages = array_values(array_filter(array_map('intval', explode(',', is_string($pagesOption) ? $pagesOption : '1')), fn (int $p) => $p > 0));
        $modes = array_map('trim', explode(',', is_string($modesOption) ? $modesOption : 'html,table'));
        $results = [];

        foreach ($pages as $p) {
            $rows = $p * self::ROWS_PER_PAGE;
            if (in_array('html', $modes, true)) {
                $html = $this->html($rows);
                $results[] = $this->measure('html', $p, $rows, function (string $path) use ($pdf, $html) {
                    $r = $pdf->loadHtml($html)->save($path);

                    return [$r->pages, $r->bytes, $r->nativePeakRssBytes];
                }, $temp);
                if ($this->option('dompdf')) {
                    $results[] = $this->dompdf($p, $rows, $html, $temp);
                }
                unset($html);
            }
            if (in_array('table', $modes, true)) {
                $results[] = $this->measure('table', $p, $rows, function (string $path) use ($pdf, $rows) {
                    $r = $pdf->table()
                        ->columns(['Invoice Number', ['label' => 'Customer', 'width' => 2], ['label' => 'Amount', 'align' => 'right'], 'Status'])
                        ->rows($this->rows($rows))
                        ->footer(right: 'Page {page}')
                        ->save($path);

                    return [$r->pages, $r->bytes, $r->nativePeakRssBytes];
                }, $temp);
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($results, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        $this->table(
            ['Engine', 'Target pages', 'Rows', 'Pages', 'Time (ms)', 'PHP peak (MB)', 'Native peak RSS (MB)', 'Size (KB)', 'Error'],
            array_map(fn (array $r) => [
                $r['engine'], $r['target_pages'], $r['rows'], $r['pages'] ?? '-', $r['ms'] ?? '-',
                $r['php_peak_mb'] ?? '-', $r['native_rss_mb'] ?? '-', isset($r['bytes']) ? round($r['bytes'] / 1024) : '-', $r['error'] ?? '',
            ], $results),
        );
        $this->line('PHP peak is measured with memory_reset_peak_usage() per run; native RSS is reported by the renderer (getrusage).');

        return self::SUCCESS;
    }

    /**
     * @param  callable(string): array{0:int,1:int,2:int}  $run
     * @return array<string, mixed>
     */
    private function measure(string $engine, int $targetPages, int $rows, callable $run, TemporaryFiles $temp): array
    {
        $path = $temp->path();
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $start = hrtime(true);
        try {
            [$pages, $bytes, $rss] = $run($path);
            $result = [
                'pages' => $pages,
                'bytes' => $bytes,
                'native_rss_mb' => $rss > 0 ? round($rss / 1048576, 1) : null,
            ];
        } catch (Throwable $e) {
            $result = ['error' => $e->getMessage()];
        }
        $result += [
            'engine' => $engine,
            'target_pages' => $targetPages,
            'rows' => $rows,
            'ms' => (int) round((hrtime(true) - $start) / 1e6),
            'php_peak_mb' => round((memory_get_peak_usage() - $base) / 1048576, 1),
        ];
        $temp->delete($path);

        return $result;
    }

    /** @return array<string, mixed> */
    private function dompdf(int $p, int $rows, string $html, TemporaryFiles $temp): array
    {
        if (! class_exists(Dompdf::class)) {
            return ['engine' => 'dompdf', 'target_pages' => $p, 'rows' => $rows, 'error' => 'dompdf/dompdf not installed'];
        }

        return $this->measure('dompdf', $p, $rows, function (string $path) use ($html) {
            $dompdf = new Dompdf(['isRemoteEnabled' => false]);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4');
            $dompdf->render();
            $out = (string) $dompdf->output();
            file_put_contents($path, $out);

            return [$dompdf->getCanvas()->get_page_count(), strlen($out), 0];
        }, $temp);
    }

    private function html(int $rows): string
    {
        $body = '';
        foreach ($this->rows($rows) as [$a, $b, $c, $d]) {
            $body .= "<tr><td>{$a}</td><td>{$b}</td><td class=\"n\">{$c}</td><td>{$d}</td></tr>";
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            .'@page{size:A4;margin:15mm}body{font-family:sans-serif;font-size:10pt}'
            .'table{width:100%;border-collapse:collapse}th{background:#1f3a5f;color:#fff;text-align:left;padding:4px}'
            .'td{border-bottom:1px solid #ddd;padding:3px 4px}td.n{text-align:right}tr{break-inside:avoid}'
            .'</style></head><body><h1>Invoice report</h1><table><thead><tr><th>Invoice Number</th><th>Customer</th>'
            .'<th>Amount</th><th>Status</th></tr></thead><tbody>'.$body.'</tbody></table></body></html>';
    }

    /** @return Generator<int, array{0:string,1:string,2:string,3:string}> */
    private function rows(int $count): Generator
    {
        $status = ['paid', 'open', 'overdue'];
        for ($i = 1; $i <= $count; $i++) {
            yield [sprintf('INV-%07d', $i), 'Customer '.($i % 9999).' Ltd. Ünïcødé', number_format($i * 1.37, 2, '.', ''), $status[$i % 3]];
        }
    }
}
