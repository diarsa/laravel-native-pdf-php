<?php

require __DIR__.'/vendor/autoload.php';
$d = new Dompdf\Dompdf(['isRemoteEnabled' => false]);
$d->loadHtml(file_get_contents($argv[1]));
$d->setPaper('A4');
$d->render();
file_put_contents($argv[2], $d->output());
fwrite(STDERR, 'php_peak_mb='.round(memory_get_peak_usage(true) / 1048576, 1)."\n");
