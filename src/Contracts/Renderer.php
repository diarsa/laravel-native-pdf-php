<?php

namespace NativePdf\Contracts;

use Closure;
use NativePdf\Engine\HtmlJob;
use NativePdf\Engine\TableJob;
use NativePdf\RenderResult;

/**
 * A rendering engine. Implementations write the PDF to $outputPath (which
 * must not exist yet) and never return the PDF bytes, so callers decide
 * whether the document ever enters PHP memory.
 */
interface Renderer
{
    /** @param (Closure(): bool)|null $cancelled */
    public function renderHtml(HtmlJob $job, string $outputPath, ?Closure $cancelled = null): RenderResult;

    /** @param (Closure(): bool)|null $cancelled */
    public function renderTable(TableJob $job, string $outputPath, ?Closure $cancelled = null): RenderResult;
}
