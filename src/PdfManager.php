<?php

namespace NativePdf;

use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory as ViewFactory;
use NativePdf\Contracts\Renderer;
use NativePdf\Exceptions\NativePdfException;
use NativePdf\Support\AssetResolver;
use NativePdf\Support\Config;
use NativePdf\Support\FontManager;
use NativePdf\Support\TemporaryFiles;

/**
 * Entry point behind the Pdf facade. Stateless apart from immutable config
 * and services, so it is safe as a singleton under Octane and queue workers;
 * every loadView()/loadHtml()/table() call returns a new builder.
 */
class PdfManager
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly TemporaryFiles $temporaryFiles,
        private readonly AssetResolver $assets,
        private readonly FontManager $fonts,
    ) {}

    /**
     * Render a Blade view to HTML now and wrap it in a builder.
     *
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $mergeData
     */
    public function loadView(string $view, array $data = [], array $mergeData = []): HtmlPdf
    {
        $html = $this->app->make(ViewFactory::class)->make($view, $data, $mergeData)->render();

        return new HtmlPdf($this, $html);
    }

    public function loadHtml(string $html): HtmlPdf
    {
        return new HtmlPdf($this, $html);
    }

    /** Load an HTML file from disk. Relative URLs resolve against the configured base path. */
    public function loadFile(string $path): HtmlPdf
    {
        $html = @file_get_contents($path);
        if ($html === false) {
            throw new NativePdfException("Cannot read HTML file {$path}.");
        }

        return new HtmlPdf($this, $html);
    }

    /** Start a large-dataset table report. */
    public function table(): TablePdf
    {
        return new TablePdf($this);
    }

    public function renderer(): Renderer
    {
        return $this->app->make(Renderer::class);
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function temporaryFiles(): TemporaryFiles
    {
        return $this->temporaryFiles;
    }

    public function assets(): AssetResolver
    {
        return $this->assets;
    }

    public function fonts(): FontManager
    {
        return $this->fonts;
    }

    public function filesystem(): FilesystemFactory
    {
        return $this->app->make(FilesystemFactory::class);
    }

    /**
     * Make sure a response file is removed once the request finishes, even on
     * servers that do not honour BinaryFileResponse::deleteFileAfterSend()
     * (e.g. Octane/Swoole sendfile). Stale files are also swept periodically.
     */
    public function deleteAfterResponse(string $path): void
    {
        $this->app->terminating(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });
    }
}
