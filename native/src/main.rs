//! `native-pdf` — the native renderer behind the laravel-native-pdf-php package.
//!
//! Subcommands:
//! * `html`    — HTML/CSS (e.g. a rendered Blade view) to PDF via Fulgur.
//! * `table`   — large tabular reports from NDJSON on stdin via Krilla.
//! * `version` — machine-readable build information.
//!
//! On success one JSON report line is printed to stdout. On failure one JSON
//! error line is printed to stderr and the exit status identifies the class
//! of error (see `error.rs`).

mod error;
mod fonts;
mod guard;
mod html;
mod images;
mod output;
mod page;
mod table;

use clap::{Args, Parser, Subcommand};
use error::Result;
use std::path::PathBuf;
use std::time::{Duration, Instant};

pub const VERSION: &str = env!("CARGO_PKG_VERSION");

thread_local! {
    /// Original stdout, kept for the JSON report after fd 1 is silenced.
    static REPORT_OUT: std::cell::RefCell<Option<std::fs::File>> = const { std::cell::RefCell::new(None) };
}

#[derive(Parser)]
#[command(
    name = "native-pdf",
    version,
    about = "Native PDF renderer for laravel-native-pdf-php"
)]
struct Cli {
    #[command(subcommand)]
    cmd: Cmd,
}

#[derive(Subcommand)]
enum Cmd {
    /// Print version and engine information as JSON.
    Version,
    /// Render HTML/CSS to PDF.
    Html(html::HtmlArgs),
    /// Render a large table from NDJSON read on stdin.
    Table(table::TableArgs),
}

/// Options common to both rendering modes.
#[derive(Args, Debug, Clone)]
pub struct CommonArgs {
    /// Output PDF path. Must not exist yet.
    #[arg(long, short = 'o')]
    pub output: PathBuf,
    /// Paper: a3, a4, a5, a6, b4, b5, letter, legal, tabloid, executive or WxH (mm).
    #[arg(long, default_value = "a4")]
    pub paper: String,
    #[arg(long)]
    pub landscape: bool,
    /// Margins in mm, CSS shorthand ("15" or "10 15 10 15").
    #[arg(long, default_value = "15")]
    pub margin: String,
    #[arg(long)]
    pub title: Option<String>,
    #[arg(long)]
    pub author: Option<String>,
    /// Extra font files (TTF/OTF/TTC/WOFF2). Repeatable.
    #[arg(long = "font")]
    pub fonts: Vec<PathBuf>,
    /// Abort when the document would exceed this many pages.
    #[arg(long)]
    pub max_pages: Option<usize>,
    /// Abort when the PDF would exceed this many bytes.
    #[arg(long)]
    pub max_output_bytes: Option<u64>,
    /// Abort when input exceeds this many bytes.
    #[arg(long, default_value_t = 50 * 1024 * 1024)]
    pub max_input_bytes: u64,
    /// Address-space limit (Linux only; use container limits elsewhere).
    #[arg(long)]
    pub max_memory_mb: Option<u64>,
    /// CPU-time limit (RLIMIT_CPU).
    #[arg(long)]
    pub max_cpu_seconds: Option<u64>,
    /// Wall-clock limit enforced inside the process.
    #[arg(long)]
    pub timeout_seconds: Option<u64>,
}

impl CommonArgs {
    pub fn geometry(&self) -> Result<page::PageGeometry> {
        page::PageGeometry::parse(&self.paper, self.landscape, &self.margin)
    }
}

pub struct Report {
    pub mode: &'static str,
    pub pages: usize,
    pub bytes: usize,
    pub rows: Option<u64>,
    pub warnings: Vec<String>,
}

fn prepare(common: &CommonArgs) -> Result<Vec<String>> {
    REPORT_OUT.with(|r| *r.borrow_mut() = guard::silence_stdout());
    guard::start_watchdog(common.timeout_seconds.map(Duration::from_secs));
    guard::apply_rlimits(common.max_memory_mb, common.max_cpu_seconds)
}

fn run(cli: Cli) -> Result<()> {
    let started = Instant::now();
    let (report, mut warnings) = match cli.cmd {
        Cmd::Version => {
            println!(
                "{}",
                serde_json::json!({
                    "name": "native-pdf",
                    "version": VERSION,
                    "html_engine": "fulgur 0.41.0",
                    "table_engine": "krilla 0.7",
                    "os": std::env::consts::OS,
                    "arch": std::env::consts::ARCH,
                    "rlimit_as_enforced": cfg!(target_os = "linux"),
                })
            );
            return Ok(());
        }
        Cmd::Html(args) => {
            let w = prepare(&args.common)?;
            (html::run(&args)?, w)
        }
        Cmd::Table(args) => {
            let w = prepare(&args.common)?;
            (table::run(&args)?, w)
        }
    };
    warnings.extend(report.warnings.iter().cloned());
    let line = format!(
        "{}\n",
        serde_json::json!({
            "ok": true,
            "mode": report.mode,
            "pages": report.pages,
            "bytes": report.bytes,
            "rows": report.rows,
            "elapsed_ms": started.elapsed().as_millis() as u64,
            "peak_rss_bytes": guard::peak_rss_bytes(),
            "warnings": warnings,
        })
    );
    REPORT_OUT.with(|r| match r.borrow_mut().as_mut() {
        Some(f) => {
            use std::io::Write;
            let _ = f.write_all(line.as_bytes());
        }
        None => print!("{line}"),
    });
    Ok(())
}

fn main() {
    let cli = Cli::parse();
    if let Err(e) = run(cli) {
        eprintln!("{}", e.to_json());
        std::process::exit(e.kind.exit_status());
    }
}
