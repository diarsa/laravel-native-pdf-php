# laravel-native-pdf-php

**Turn your Laravel pages and data into PDF files: fast, light, and simple to set up.**

Many PDF tools need a whole web browser (like Chrome) running in the background.
This one doesn't. It ships a small, fast program that does the work, so your
server stays light and your PDFs come out quickly, even with thousands of pages.

> **Early release (0.1.x).** It works and is tested, but some details may
> change before version 1.0.

## What can it do?

- **Make a PDF from a Blade view or HTML.** Use the templates you already have
  (invoices, receipts, letters, reports).
- **Make huge table reports.** Export hundreds of thousands of rows (for
  example, every order this year) without running out of memory.
- **Stay safe.** It never downloads anything from the internet while making a
  PDF, and it only reads files from folders you allow.

## How fast is it?

On a normal laptop:

| Job | This package | Other popular tools |
|---|---|---|
| 1-page invoice | 0.1 seconds | about the same (DomPDF) to 9× slower |
| 100-page report | 0.3 seconds | 4–22× slower |
| 200,000-row table (4,762 pages) | 6 seconds, ~105 MB of memory | none of them finished |

For a one-page PDF, it is about as fast as DomPDF. It is much faster for long
documents and big tables.
[See the full benchmark results](docs/benchmark-results.md).

## What you need

- PHP 8.2 or newer, and Laravel 11, 12 or 13
- A Linux server (most common versions) or a Mac

## Installation

Run these three commands in your Laravel project:

```bash
composer require diarsa/laravel-native-pdf-php
php artisan native-pdf:install   # downloads the PDF program and checks it is genuine
php artisan native-pdf:doctor    # checks that everything works
```

That's it.

## How to use it

### 1. A PDF from a Blade view

```php
use NativePdf\Facades\Pdf;

// Let the user download the PDF
return Pdf::loadView('invoices.show', ['invoice' => $invoice])
    ->setPaper('a4')
    ->download('invoice.pdf');
```

Other things you can do with the result:

```php
->inline('invoice.pdf')                     // show it in the browser
->save(storage_path('app/invoice.pdf'))     // save it to a file
->disk('s3')->save('invoices/1.pdf')        // save it to S3 or another disk
```

You can also start from plain HTML:

```php
Pdf::loadHtml('<h1>Hello</h1>')->save(storage_path('app/hello.pdf'));
```

### 2. Page numbers, headers and footers

Add this CSS to your view:

```html
<style>
  @page {
    size: A4;
    margin: 20mm 15mm;
    @bottom-center { content: "Page " counter(page) " of " counter(pages); }
  }
  .page-break { break-after: page; }  /* start a new page */
</style>
```

### 3. A big table report

For large amounts of data, use table mode. It reads the rows one at a time, so
memory stays low no matter how many rows you have.

```php
use NativePdf\Facades\Pdf;

Pdf::table()
    ->columns(['Invoice Number', 'Customer', 'Amount'])
    ->rowsFromQuery(Invoice::query(), fn ($invoice) => [
        $invoice->number,
        $invoice->customer->name,
        $invoice->amount,
    ])
    ->title('Invoices 2026')
    ->footer(right: 'Page {page}')
    ->save(storage_path('app/invoices-2026.pdf'));
```

### Which one should I use?

| If you want… | Use |
|---|---|
| A nicely designed document (invoice, letter, certificate) | `Pdf::loadView()` |
| A long list of data (export, report with many rows) | `Pdf::table()` |

## Images, styles and fonts

- **Images:** put them in `public/` and use them as usual, e.g.
  `<img src="{{ asset('images/logo.png') }}">`. PNG, JPG, GIF and SVG work.
- **CSS:** use a `<style>` tag, or link a CSS file from `public/`.
- **Fonts:** put `.ttf` or `.otf` files in `storage/fonts` and use their name in
  your CSS. A basic font is already included.

**Good to know:** this is not a web browser. JavaScript does not run, and
images or CSS from other websites (`https://...`) are not loaded. Always check
how your PDF looks. [What HTML and CSS are supported](docs/html-support.md).

## Something went wrong?

1. Run `php artisan native-pdf:doctor`. It tells you what is wrong.
2. Read the error message. It usually says what to change.
3. Still stuck? Open an issue on GitHub.

## Learn more

- [Full guide](docs/guide.md): every option, settings, queues, limits and errors
- [Supported HTML and CSS](docs/html-support.md)
- [Security details](docs/security.md)
- [Benchmark results](docs/benchmark-results.md)

## License

MIT, free to use in personal and commercial projects. The included Noto Sans
fonts use the SIL Open Font License 1.1. Other components:
[THIRD_PARTY.md](THIRD_PARTY.md).
