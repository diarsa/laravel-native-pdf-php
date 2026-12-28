<?php

namespace NativePdf;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Generator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use JsonException;
use NativePdf\Engine\TableJob;
use NativePdf\Exceptions\InvalidInputException;
use NativePdf\Table\TableRow;
use Stringable;
use UnitEnum;

/**
 * Large dataset mode: a table streamed row by row to the native renderer.
 *
 * Rows are pulled lazily from any iterable (LazyCollection, Generator,
 * Eloquent cursor()/lazyById()) and written to the renderer's stdin as NDJSON
 * with backpressure, so PHP memory stays flat regardless of row count.
 * The renderer lays out and compresses each page as soon as it fills; it
 * keeps only the compressed PDF built so far (a few KB per page).
 */
class TablePdf extends PdfBuilder
{
    /** @var list<array{label: string, width: float, align: string}> */
    private array $columns = [];

    /** @var list<string|int|null> source keys for associative rows */
    private array $keys = [];

    /** @var iterable<mixed> */
    private iterable $rows = [];

    /** @var array<string, mixed> */
    private array $style = [];

    private ?string $subtitle = null;

    /** @var list<string>|null */
    private ?array $fonts = null;

    private ?string $boldFont = null;

    /** @var array{before: list<array{source: string|HtmlPdf, width_mm: ?float, align: string}>, after: list<array{source: string|HtmlPdf, width_mm: ?float, align: string}>} */
    private array $blocks = ['before' => [], 'after' => []];

    /**
     * Columns as labels, or arrays with label/width/align/key:
     *
     *     ->columns(['Invoice', 'Customer', ['label' => 'Amount', 'align' => 'right', 'width' => 0.8]])
     *     ->columns(['number' => 'Invoice', 'amount' => ['label' => 'Amount', 'align' => 'right']])
     *
     * String keys (or 'key') select values from associative rows / models.
     *
     * @param  array<array-key, string|array{label?: string, width?: int|float, align?: string, key?: string}>  $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = [];
        $this->keys = [];
        foreach ($columns as $key => $column) {
            $def = is_array($column) ? $column : ['label' => (string) $column];
            $align = strtolower((string) ($def['align'] ?? 'left'));
            if (! in_array($align, ['left', 'center', 'right'], true)) {
                throw new InvalidInputException("Column alignment must be left, center or right, got '{$align}'.", 'invalid_input');
            }
            $this->columns[] = [
                'label' => (string) ($def['label'] ?? (is_string($key) ? $key : '')),
                'width' => (float) ($def['width'] ?? 1),
                'align' => $align,
            ];
            $this->keys[] = $def['key'] ?? (is_string($key) ? $key : null);
        }

        return $this;
    }

    /**
     * Row source: arrays (list or keyed by column key), Arrayable/models, or
     * TableRow instances. Consumed exactly once, lazily.
     *
     * @param  iterable<mixed>  $rows
     */
    public function rows(iterable $rows): static
    {
        $this->rows = $rows;

        return $this;
    }

    /**
     * Stream rows from a query in chunks (lazyById), mapping each record.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  Closure(mixed): mixed  $map
     */
    public function rowsFromQuery(EloquentBuilder|QueryBuilder $query, Closure $map, int $chunkSize = 1000, string $column = 'id'): static
    {
        $this->rows = $query->lazyById($chunkSize, $column)->map($map);

        return $this;
    }

    /** Title shown on the first page (also used as PDF metadata title). */
    public function title(string $title): static
    {
        $this->style['title'] = $title;

        return parent::title($title);
    }

    public function subtitle(string $subtitle): static
    {
        $this->subtitle = $subtitle;

        return $this;
    }

    /** Text in the top margin of every page. "{page}" becomes the page number. */
    public function header(string $left = '', string $center = '', string $right = ''): static
    {
        $this->style['header'] = compact('left', 'center', 'right');

        return $this;
    }

    /**
     * Text in the bottom margin of every page. "{page}" becomes the page number.
     * The total page count is not available in streaming mode.
     */
    public function footer(string $left = '', string $center = '', string $right = ''): static
    {
        $this->style['footer'] = compact('left', 'center', 'right');

        return $this;
    }

    public function repeatTableHeader(bool $repeat = true): static
    {
        $this->style['repeat_header'] = $repeat;

        return $this;
    }

    public function fontSize(float $points): static
    {
        $this->style['font_size'] = $points;

        return $this;
    }

    public function lineHeight(float $multiplier): static
    {
        $this->style['line_height'] = $multiplier;

        return $this;
    }

    /** Cell padding in points. */
    public function padding(float $vertical, float $horizontal): static
    {
        $this->style['padding'] = [$vertical, $horizontal];

        return $this;
    }

    /** Alternate row background (#rgb / #rrggbb), or null to disable. */
    public function zebra(?string $color = '#f5f7fa'): static
    {
        $this->style['zebra'] = $color;

        return $this;
    }

    /** 'rows' (horizontal rules), 'grid' or 'none'. */
    public function borders(string $mode, ?string $color = null): static
    {
        $this->style['borders'] = $mode;
        if ($color !== null) {
            $this->style['border_color'] = $color;
        }

        return $this;
    }

    public function headerStyle(string $background, string $color = '#ffffff'): static
    {
        $this->style['header_background'] = $background;
        $this->style['header_color'] = $color;

        return $this;
    }

    public function textColor(string $color): static
    {
        $this->style['color'] = $color;

        return $this;
    }

    /**
     * Fonts for this table: the first replaces the bundled Noto Sans, the rest
     * are per-character fallbacks (e.g. a CJK font).
     *
     * @param  list<string>  $paths
     */
    public function fonts(array $paths, ?string $bold = null): static
    {
        $this->fonts = $paths;
        $this->boldFont = $bold;

        return $this;
    }

    /**
     * A block on page 1 above the title, e.g. a letterhead (kop surat):
     *
     *     ->before(Pdf::loadView('pdf.letterhead')->setPaper([277, 40])->margins(0))
     *     ->before(public_path('img/banner.png'), widthMm: 120)
     *
     * $source is an HtmlPdf (rendered first; its first page is embedded as
     * vectors, so make the page as tall as the content) or a PDF/PNG/JPEG
     * file inside assets.allowed_paths. Natural size (PDF page size, images
     * at 96 dpi), scaled down to the content width; $widthMm sets the width.
     * Call more than once to stack blocks.
     */
    public function before(string|HtmlPdf $source, ?float $widthMm = null, string $align = 'center'): static
    {
        $this->blocks['before'][] = $this->block($source, $widthMm, $align);

        return $this;
    }

    /**
     * A block below the last row, e.g. totals or signatures. It moves to a
     * new page when it does not fit. Same arguments as before().
     */
    public function after(string|HtmlPdf $source, ?float $widthMm = null, string $align = 'center'): static
    {
        $this->blocks['after'][] = $this->block($source, $widthMm, $align);

        return $this;
    }

    /** @return array{source: string|HtmlPdf, width_mm: ?float, align: string} */
    private function block(string|HtmlPdf $source, ?float $widthMm, string $align): array
    {
        $align = strtolower($align);
        if (! in_array($align, ['left', 'center', 'right'], true)) {
            throw new InvalidInputException("Block alignment must be left, center or right, got '{$align}'.", 'invalid_input');
        }
        if ($widthMm !== null && (! is_finite($widthMm) || $widthMm <= 0)) {
            throw new InvalidInputException('Block width must be a positive number of millimetres.', 'invalid_input');
        }
        if (is_string($source)) {
            $source = $this->manager->assets()->file($source, 'table block');
        }

        return ['source' => $source, 'width_mm' => $widthMm, 'align' => $align];
    }

    /**
     * @param  array<string, array<int, string>>  $paths  rendered block files by position and block index (renderTo)
     * @return array<string, mixed> the spec line sent to the renderer
     */
    public function spec(array $paths = []): array
    {
        if ($this->columns === []) {
            throw new InvalidInputException('Pdf::table() needs columns(): call ->columns([...]) before rendering.', 'invalid_input');
        }
        $spec = ['columns' => $this->columns] + $this->style;
        if ($this->subtitle !== null) {
            $spec['subtitle'] = $this->subtitle;
        }
        foreach ($this->blocks as $position => $blocks) {
            foreach ($blocks as $i => $block) {
                $path = $paths[$position][$i] ?? (is_string($block['source']) ? $block['source'] : '(HtmlPdf, rendered at render time)');
                $spec[$position][] = array_filter(
                    ['path' => $path, 'width_mm' => $block['width_mm'], 'align' => $block['align']],
                    fn ($v) => $v !== null,
                );
            }
        }

        return $spec;
    }

    protected function renderTo(string $path): RenderResult
    {
        $config = $this->manager->config();
        $fontManager = $this->manager->fonts();
        $fonts = $fontManager->resolve($this->fonts ?? $config->list('fonts.table_fonts'));
        $bold = $this->boldFont ?? ($this->fonts === null ? $config->nullableString('fonts.table_bold_font') : null);

        // HtmlPdf blocks are rendered to temporary PDFs first and removed afterwards.
        $paths = [];
        $rendered = [];
        $warnings = [];
        try {
            foreach ($this->blocks as $position => $blocks) {
                foreach ($blocks as $i => $block) {
                    if ($block['source'] instanceof HtmlPdf) {
                        $result = $block['source']->render();
                        $rendered[] = $result->path;
                        $paths[$position][$i] = $result->path;
                        // e.g. an image the letterhead could not load
                        foreach ($result->warnings as $warning) {
                            $warnings[] = "{$position} block ".($i + 1).": {$warning}";
                        }
                    }
                }
            }
            $job = new TableJob(
                spec: $this->spec($paths),
                lines: $this->encodedRows(),
                page: $this->pageOptions(),
                fonts: $fonts,
                boldFont: $bold !== null ? $fontManager->resolve([$bold])[0] : null,
            );

            $result = $this->manager->renderer()->renderTable($job, $path, $this->cancelled);

            return $warnings === [] ? $result : new RenderResult(
                $result->path, $result->pages, $result->bytes, $result->rows, $result->elapsedMs,
                $result->nativePeakRssBytes, array_values(array_unique([...$result->warnings, ...$warnings])),
            );
        } finally {
            foreach ($rendered as $file) {
                $this->manager->temporaryFiles()->delete($file);
            }
        }
    }

    /** @return Generator<int, string> */
    private function encodedRows(): Generator
    {
        $n = 0;
        foreach ($this->rows as $row) {
            $n++;
            $payload = $row instanceof TableRow ? $this->normalizeSpecial($row->payload, $n) : $this->cells($row, $n);
            try {
                yield json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            } catch (JsonException $e) {
                throw new InvalidInputException("Row {$n} cannot be encoded: {$e->getMessage()} (invalid UTF-8?)", 'invalid_input');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeSpecial(array $payload, int $n): array
    {
        if (isset($payload['cells'])) {
            $payload['cells'] = $this->cells($payload['cells'], $n);
        }

        return $payload;
    }

    /** @return list<scalar|null> */
    private function cells(mixed $row, int $n): array
    {
        if ($row instanceof Arrayable) {
            $row = $row->toArray();
        } elseif (is_object($row) && ! $row instanceof \Traversable) {
            $row = get_object_vars($row);
        } elseif ($row instanceof \Traversable) {
            $row = iterator_to_array($row);
        }
        if (! is_array($row)) {
            throw new InvalidInputException('Table rows must be arrays, Arrayable objects or TableRow instances, got '.get_debug_type($row).'.', 'invalid_input');
        }

        $useKeys = ! array_is_list($row) && array_filter($this->keys, fn ($k) => $k !== null) !== [];
        $list = $useKeys ? [] : array_values($row);
        if (! $useKeys && count($list) !== count($this->columns)) {
            throw new InvalidInputException(
                sprintf('Row %d has %d cells, the table has %d columns.', $n, count($list), count($this->columns)),
                'invalid_input'
            );
        }
        $values = [];
        foreach ($this->columns as $i => $_) {
            $value = $useKeys ? ($row[$this->keys[$i] ?? $i] ?? null) : ($list[$i] ?? null);
            $values[] = $this->scalar($value);
        }

        return $values;
    }

    /** @return scalar|null */
    private function scalar(mixed $v): mixed
    {
        return match (true) {
            $v === null, is_scalar($v) => $v,
            $v instanceof BackedEnum => $v->value,
            $v instanceof UnitEnum => $v->name,
            $v instanceof DateTimeInterface => $v->format('Y-m-d H:i:s'),
            $v instanceof Stringable => (string) $v,
            default => throw new InvalidInputException('Table cells must be scalar, Stringable, enums or dates, got '.get_debug_type($v).'.', 'invalid_input'),
        };
    }
}
