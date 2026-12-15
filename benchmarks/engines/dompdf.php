<?php

use Dompdf\Options;

/* Benchmark adapter for dompdf/dompdf (in-process PHP rendering). */
require __DIR__.'/vendor/autoload.php';

[$_, $in, $out] = $argv;
$options = new Options;
$options->setIsRemoteEnabled(false);
$options->setChroot([dirname(realpath($in))]);
$options->setFontCache(sys_get_temp_dir());
$dompdf = new Dompdf\Dompdf($options);
$dompdf->setBasePath(dirname(realpath($in)));
$dompdf->loadHtml((string) file_get_contents($in));
$dompdf->setPaper('A4');
$dompdf->render();
file_put_contents($out, $dompdf->output());
echo json_encode(['php_peak_bytes' => memory_get_peak_usage(true), 'pages' => $dompdf->getCanvas()->get_page_count()]), "\n";
