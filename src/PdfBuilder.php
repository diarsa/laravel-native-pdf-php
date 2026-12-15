<?php

namespace NativePdf;

use Closure;
use Illuminate\Contracts\Support\Responsable;
use NativePdf\Engine\PageOptions;
use NativePdf\Exceptions\NativePdfException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fluent options and output methods shared by HTML and table documents.
 *
 * Memory implications of the output methods:
 * - save(), download(), inline(), stream(): the PDF goes from the native
 *   process to a file and from the file to its destination in chunks. It is
 *   never loaded into PHP memory.
 * - output(): returns the PDF as a string, so the whole file IS loaded into
 *   PHP memory. Use it only for small documents (e.g. mail attachments).
 */
abstract class PdfBuilder implements Responsable
{
    protected string $paper;

    protected bool $landscape;

    protected string $marginMm;

    protected ?string $title = null;

    protected ?string $author = null;

    protected ?string $disk = null;

    protected ?Closure $cancelled = null;

    public function __construct(protected readonly PdfManager $manager)
    {
        $config = $manager->config();
        $this->paper = $config->string('defaults.paper', 'a4');
        $this->landscape = strtolower($config->string('defaults.orientation', 'portrait')) === 'landscape';
        $this->marginMm = $config->string('defaults.margin_mm', '15');
    }

    /** Render into $path (which must not exist). */
    abstract protected function renderTo(string $path): RenderResult;

    /**
     * Paper name (a4, letter, legal, a3, ...) or [width, height] in mm.
     * DomPDF-style [0, 0, width, height] in points is accepted too.
     *
     * @param  string|array<int, int|float>  $paper
     */
    public function setPaper(string|array $paper, string $orientation = 'portrait'): static
    {
        if (is_array($paper)) {
            $values = array_values($paper);
            [$w, $h] = count($values) === 4
                ? [$values[2] * 25.4 / 72, $values[3] * 25.4 / 72]
                : [$values[0] ?? 0, $values[1] ?? 0];
            $paper = round((float) $w, 2).'x'.round((float) $h, 2);
        }
        $this->paper = strtolower(trim($paper));

        return $this->setOrientation($orientation);
    }

    public function setOrientation(string $orientation): static
    {
        $this->landscape = strtolower($orientation) === 'landscape';

        return $this;
    }

    public function landscape(): static
    {
        $this->landscape = true;

        return $this;
    }

    public function portrait(): static
    {
        $this->landscape = false;

        return $this;
    }

    /** Margins in millimetres (CSS order). */
    public function margins(float $top, ?float $right = null, ?float $bottom = null, ?float $left = null): static
    {
        $right ??= $top;
        $bottom ??= $top;
        $left ??= $right;
        $this->marginMm = implode(' ', array_map(fn (float $v) => (string) round($v, 3), [$top, $right, $bottom, $left]));

        return $this;
    }

    /** PDF document title (metadata). */
    public function title(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function author(string $author): static
    {
        $this->author = $author;

        return $this;
    }

    /** Make save() write to this filesystem disk instead of a local path. */
    public function disk(string $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    /**
     * Abort rendering (and kill the native process) when $callback returns true.
     * Polled every few milliseconds while rendering.
     *
     * @param  Closure(): bool  $callback
     */
    public function cancelWhen(Closure $callback): static
    {
        $this->cancelled = $callback;

        return $this;
    }

    /**
     * Render to a managed temporary file. The caller owns the file afterwards
     * and should delete it (or use save()/download()).
     */
    public function render(): RenderResult
    {
        $temp = $this->manager->temporaryFiles();
        $path = $temp->path();
        try {
            $result = $this->renderTo($path);
        } catch (\Throwable $e) {
            if (! $this->manager->config()->bool('debug')) {
                $temp->delete($path);
            }
            throw $e;
        }
        $temp->forget($path);

        return $result;
    }

    /**
     * Save to a local path, or to $path on the disk chosen with disk().
     * Uploads to remote disks are streamed.
     */
    public function save(string $path, ?string $disk = null): RenderResult
    {
        $disk ??= $this->disk;
        $result = $this->render();
        try {
            if ($disk !== null) {
                $stream = fopen($result->path, 'rb');
                if ($stream === false) {
                    throw new NativePdfException("Cannot read rendered PDF {$result->path}.");
                }
                try {
                    if ($this->manager->filesystem()->disk($disk)->writeStream($path, $stream) === false) {
                        throw new NativePdfException("Writing {$path} to disk '{$disk}' failed.");
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                return $result->withPath($path);
            }

            $dir = dirname($path);
            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                throw new NativePdfException("Cannot create directory {$dir}.");
            }
            // rename() is atomic on the same filesystem; fall back to copy across devices.
            if (! @rename($result->path, $path)) {
                if (! @copy($result->path, $path)) {
                    throw new NativePdfException("Cannot write {$path}.");
                }
            }

            return $result->withPath($path);
        } finally {
            if (is_file($result->path)) {
                @unlink($result->path);
            }
        }
    }

    /** Attachment download response; the file is streamed by the web server/PHP. */
    public function download(string $filename = 'document.pdf'): BinaryFileResponse
    {
        return $this->fileResponse($filename, HeaderUtils::DISPOSITION_ATTACHMENT);
    }

    /** Inline (open in browser) response. */
    public function inline(string $filename = 'document.pdf'): BinaryFileResponse
    {
        return $this->fileResponse($filename, HeaderUtils::DISPOSITION_INLINE);
    }

    /**
     * Inline response written in 64 KiB chunks from a StreamedResponse
     * (for servers/proxies that mishandle BinaryFileResponse).
     */
    public function stream(string $filename = 'document.pdf'): StreamedResponse
    {
        $result = $this->render();
        $path = $result->path;
        $this->manager->deleteAfterResponse($path);

        return new StreamedResponse(function () use ($path): void {
            $handle = fopen($path, 'rb');
            try {
                while ($handle !== false && ! feof($handle)) {
                    echo fread($handle, 65536);
                    flush();
                }
            } finally {
                if ($handle !== false) {
                    fclose($handle);
                }
                @unlink($path);
            }
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) $result->bytes,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $filename, $this->fallbackName($filename)),
        ]);
    }

    /**
     * The PDF as a string. Loads the whole document into PHP memory.
     */
    public function output(): string
    {
        $result = $this->render();
        try {
            $bytes = file_get_contents($result->path);
            if ($bytes === false) {
                throw new NativePdfException("Cannot read rendered PDF {$result->path}.");
            }

            return $bytes;
        } finally {
            @unlink($result->path);
        }
    }

    public function toResponse($request): Response
    {
        return $this->inline();
    }

    protected function pageOptions(): PageOptions
    {
        return new PageOptions($this->paper, $this->landscape, $this->marginMm, $this->title, $this->author);
    }

    private function fileResponse(string $filename, string $disposition): BinaryFileResponse
    {
        $result = $this->render();
        $this->manager->deleteAfterResponse($result->path);
        $response = new BinaryFileResponse($result->path, 200, ['Content-Type' => 'application/pdf'], false);
        $response->setContentDisposition($disposition, $filename, $this->fallbackName($filename));
        $response->deleteFileAfterSend(true);

        return $response;
    }

    private function fallbackName(string $filename): string
    {
        $ascii = preg_replace('/[^\x20-\x7e]|[\/\\\\%"]/', '_', $filename) ?? 'document.pdf';

        return $ascii !== '' ? $ascii : 'document.pdf';
    }
}
