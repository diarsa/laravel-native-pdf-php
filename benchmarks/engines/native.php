<?php

/*
 * Benchmark adapter: renders through the package's real PHP code path
 * (NativeBinaryRenderer + ProcessRunner + streaming), without booting Laravel.
 *
 *   php native.php html  <in.html>  <out.pdf> [--font file]...
 *   php native.php table <in.ndjson> <out.pdf>
 *
 * Prints one JSON line: php_peak_bytes, native_peak_rss_bytes, pages, rows.
 */

use NativePdf\Binary\BinaryManager;
use NativePdf\Binary\Platform;
use NativePdf\Engine\HtmlJob;
use NativePdf\Engine\NativeBinaryRenderer;
use NativePdf\Engine\PageOptions;
use NativePdf\Engine\TableJob;
use NativePdf\Process\ConcurrencyLimiter;
use NativePdf\Process\ProcessRunner;
use NativePdf\Support\Config;

require __DIR__.'/../../vendor/autoload.php';

[$_, $mode, $in, $out] = $argv;
$fonts = [];
for ($i = 4; $i < $argc; $i++) {
    if ($argv[$i] === '--font') {
        $fonts[] = realpath($argv[++$i]);
    }
}
$binary = getenv('NATIVE_PDF_BINARY') ?: __DIR__.'/../../native/target/release/native-pdf';
$tmp = sys_get_temp_dir();
$config = new Config([
    'timeout' => 900,
    'threads' => getenv('NATIVE_PDF_THREADS') !== false ? (int) getenv('NATIVE_PDF_THREADS') : 2,
    'limits' => ['max_html_bytes' => 512 << 20, 'max_table_input_bytes' => 8 << 30, 'max_pages' => 100000],
    'assets' => ['allowed_paths' => [dirname(realpath($in)), realpath(__DIR__.'/../fixtures')]],
]);
$renderer = new NativeBinaryRenderer(
    new BinaryManager($binary, $tmp, 'https://invalid/{asset}', __DIR__.'/../../resources/binaries.json', Platform::current()),
    new ProcessRunner($tmp),
    new ConcurrencyLimiter($tmp.'/npdf-bench-locks', 0, 0),
    $config,
);
@unlink($out);
$page = new PageOptions('a4', false, '15');

if ($mode === 'html') {
    $result = $renderer->renderHtml(new HtmlJob((string) file_get_contents($in), $page, dirname(realpath($in)), $fonts), $out);
} else {
    $handle = fopen($in, 'rb');
    $spec = json_decode((string) fgets($handle), true);
    $lines = (function () use ($handle) {
        while (($line = fgets($handle)) !== false) {
            yield $line;
        }
    })();
    $result = $renderer->renderTable(new TableJob($spec, $lines, $page), $out);
}

echo json_encode([
    'php_peak_bytes' => memory_get_peak_usage(true),
    // Peak RSS of this PHP process alone (RUSAGE_SELF). The harness cannot use
    // wait4() for this: its ru_maxrss also covers the reaped renderer child.
    'php_self_rss_bytes' => getrusage()['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024),
    'native_peak_rss_bytes' => $result->nativePeakRssBytes,
    'pages' => $result->pages,
    'rows' => $result->rows,
]), "\n";
