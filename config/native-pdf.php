<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Rendering engine
    |--------------------------------------------------------------------------
    | "native" runs the bundled Rust CLI. Additional engines can be registered
    | by binding NativePdf\Contracts\Renderer in the container.
    */
    'engine' => env('NATIVE_PDF_ENGINE', 'native'),

    /*
    |--------------------------------------------------------------------------
    | Native binary
    |--------------------------------------------------------------------------
    | binary:       explicit path; when null the binary installed by
    |               `php artisan native-pdf:install` is used.
    | install_path: where native-pdf:install puts binaries (outside vendor/
    |               so `composer install` does not wipe them).
    | download_url: release asset URL template ({version}, {asset}). Only
    |               HTTPS is accepted; downloads are checked against the
    |               SHA-256 checksums shipped inside this package.
    */
    'binary' => env('NATIVE_PDF_BINARY'),
    'install_path' => env('NATIVE_PDF_INSTALL_PATH', storage_path('native-pdf/bin')),
    'download_url' => env(
        'NATIVE_PDF_DOWNLOAD_URL',
        'https://github.com/diarsa/laravel-native-pdf-php/releases/download/v{version}/{asset}'
    ),

    /*
    |--------------------------------------------------------------------------
    | Process limits
    |--------------------------------------------------------------------------
    | timeout:          wall-clock seconds; enforced by PHP (kill) and by the
    |                   native process itself.
    | max_memory_mb:    address-space limit (RLIMIT_AS) on Linux. On macOS it
    |                   is not enforced: rely on container limits. Note that
    |                   PHP's memory_limit does NOT cover the native process.
    | max_cpu_seconds:  RLIMIT_CPU for the native process.
    | threads:          worker threads per HTML render (RAYON_NUM_THREADS).
    |                   1 minimises memory; null uses every CPU core.
    */
    'timeout' => (int) env('NATIVE_PDF_TIMEOUT', 120),
    'max_memory_mb' => env('NATIVE_PDF_MAX_MEMORY_MB') !== null ? (int) env('NATIVE_PDF_MAX_MEMORY_MB') : 1024,
    'max_cpu_seconds' => env('NATIVE_PDF_MAX_CPU_SECONDS') !== null ? (int) env('NATIVE_PDF_MAX_CPU_SECONDS') : null,
    'threads' => env('NATIVE_PDF_THREADS') !== null ? (int) env('NATIVE_PDF_THREADS') : 2,

    /*
    |--------------------------------------------------------------------------
    | Concurrency
    |--------------------------------------------------------------------------
    | Maximum native renders running at once on this host, shared by every
    | PHP-FPM worker, Octane worker and queue worker (file locks in
    | lock_path). wait_timeout: seconds to wait for a free slot.
    */
    'concurrency' => [
        'max_processes' => (int) env('NATIVE_PDF_MAX_PROCESSES', 4),
        'wait_timeout' => (int) env('NATIVE_PDF_SLOT_WAIT', 60),
        'lock_path' => env('NATIVE_PDF_LOCK_PATH', storage_path('native-pdf/locks')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Temporary files
    |--------------------------------------------------------------------------
    | Every render writes to a unique file here first. Files older than
    | stale_after seconds (left behind by crashed workers) are swept.
    */
    'temp_path' => env('NATIVE_PDF_TEMP_PATH', storage_path('native-pdf/tmp')),
    'temp_stale_after' => 3600,

    /*
    |--------------------------------------------------------------------------
    | Input / output limits
    |--------------------------------------------------------------------------
    */
    'limits' => [
        'max_html_bytes' => 20 * 1024 * 1024,
        'max_table_input_bytes' => 4 * 1024 * 1024 * 1024,
        'max_output_bytes' => 512 * 1024 * 1024,
        'max_pages' => 20000,
        // Per image file, and decoded area checked from the header before
        // decoding (decompression bomb protection).
        'max_image_bytes' => 32 * 1024 * 1024,
        'max_image_pixels' => 50_000_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Assets
    |--------------------------------------------------------------------------
    | base_path:     relative URLs in HTML (<img src>, <link href>, @import)
    |                resolve against this directory, and the document cannot
    |                read anything outside it. null disables local assets.
    | allowed_paths: directories from which extra stylesheets and fonts may be
    |                passed to the renderer.
    | local_url_prefixes: your app's own URLs. Images referenced as
    |                asset('img/logo.png') (https://app.test/img/logo.png) are
    |                then read from base_path instead of the network.
    | Remote http(s) resources are never fetched by the native engine.
    */
    'assets' => [
        'local_url_prefixes' => array_values(array_filter([env('APP_URL'), env('ASSET_URL')])),
        'base_path' => public_path(),
        'allowed_paths' => [
            public_path(),
            resource_path(),
            storage_path('fonts'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fonts
    |--------------------------------------------------------------------------
    | Noto Sans (Latin, Greek, Cyrillic) is bundled in the binary. Fonts found
    | in `directories` (ttf, otf, ttc, woff2) are added to every HTML render;
    | reference them by family name in CSS. For table mode, the first font in
    | `table_fonts` replaces the bundled face and later ones are fallbacks
    | (e.g. a CJK font).
    */
    'fonts' => [
        'directories' => [
            storage_path('fonts'),
        ],
        'table_fonts' => [],
        'table_bold_font' => null,
        'system_fonts' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'paper' => 'a4',
        'orientation' => 'portrait',
        'margin_mm' => '15',
    ],

    /*
    |--------------------------------------------------------------------------
    | Diagnostics
    |--------------------------------------------------------------------------
    | log_channel: when set, every render logs mode, pages, bytes, timing and
    |              native peak memory at debug level.
    | debug:       keep failed renders' temp files for inspection.
    */
    'log_channel' => env('NATIVE_PDF_LOG_CHANNEL'),
    'debug' => (bool) env('NATIVE_PDF_DEBUG', false),
];
