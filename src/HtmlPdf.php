<?php

namespace NativePdf;

use NativePdf\Engine\HtmlJob;

/**
 * An HTML/CSS document (typically a rendered Blade view).
 *
 * Supported CSS is what Fulgur/Blitz implement (block, inline, flexbox, grid,
 * tables, @page, margin boxes, counters, page breaks); see docs/html-support.md.
 * JavaScript is never executed and remote URLs are never fetched.
 */
class HtmlPdf extends PdfBuilder
{
    private ?string $basePath = null;

    private bool $basePathSet = false;

    /** @var list<string> */
    private array $stylesheets = [];

    /** @var list<string> */
    private array $fonts = [];

    public function __construct(PdfManager $manager, private readonly string $html)
    {
        parent::__construct($manager);
    }

    /**
     * Directory that relative URLs resolve against. Must be inside
     * native-pdf.assets.allowed_paths. null disables local assets.
     */
    public function basePath(?string $path): static
    {
        $this->basePath = $path;
        $this->basePathSet = true;

        return $this;
    }

    /** Append a local stylesheet (must be inside an allowed path). */
    public function stylesheet(string $path): static
    {
        $this->stylesheets[] = $path;

        return $this;
    }

    /** Add a font file for this document (must be inside an allowed path). */
    public function font(string $path): static
    {
        $this->fonts[] = $path;

        return $this;
    }

    public function html(): string
    {
        return $this->html;
    }

    protected function renderTo(string $path): RenderResult
    {
        $assets = $this->manager->assets();
        $base = $this->basePathSet
            ? ($this->basePath === null ? null : $assets->basePath($this->basePath))
            : $assets->basePath();
        $fontManager = $this->manager->fonts();
        $job = new HtmlJob(
            html: $this->html,
            page: $this->pageOptions(),
            basePath: $base,
            fonts: array_values(array_unique([...$fontManager->htmlFonts(), ...$fontManager->resolve($this->fonts)])),
            stylesheets: array_map(fn (string $css) => $assets->file($css, 'stylesheet'), $this->stylesheets),
        );

        return $this->manager->renderer()->renderHtml($job, $path, $this->cancelled);
    }
}
