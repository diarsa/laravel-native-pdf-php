#!/usr/bin/env python3
"""Reproducible PDF engine benchmark.

Measures, per engine and document: wall time, CPU time, peak RSS of the PHP
process and of the native renderer, PDF size, page count, and correctness
(rows missing / duplicated / out of order, header repetition). Nothing is
estimated: a run that fails or exceeds --timeout is recorded as such.

Usage:
  python3 benchmarks/run.py --engines native-html,native-table,dompdf,wkhtmltopdf \
      --docs invoice,table_1,table_10,table_100,report_10 --repeat 3
  python3 benchmarks/run.py --concurrency 1,2,4,8 --docs invoice --engines native-html

Requires: php, pymupdf (pip install -r benchmarks/requirements.txt);
optional: wkhtmltopdf, chromium/google-chrome on PATH.
"""
import argparse
import json
import os
import platform
import re
import shutil
import statistics
import subprocess
import sys
import tempfile
import time
from concurrent.futures import ThreadPoolExecutor

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
FIX = os.path.join(HERE, "fixtures", "out")
FONTS = [os.path.join(HERE, "fixtures", "fonts", f) for f in ("NotoSerif-Regular.ttf", "NotoSerif-Bold.ttf")]
MACOS = sys.platform == "darwin"


def chromium():
    for name in ("chromium", "chromium-browser", "google-chrome", "google-chrome-stable"):
        if shutil.which(name):
            return shutil.which(name)
    mac = "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
    return mac if os.path.exists(mac) else None


def command(engine, doc, out):
    src = os.path.join(FIX, doc + (".ndjson" if engine == "native-table" else ".html"))
    if engine == "native-html":
        cmd = ["php", os.path.join(HERE, "engines", "native.php"), "html", src, out]
        for f in FONTS:
            cmd += ["--font", f]
        return cmd
    if engine == "native-table":
        return ["php", os.path.join(HERE, "engines", "native.php"), "table", src, out]
    if engine == "dompdf":
        return ["php", "-d", "memory_limit=-1", os.path.join(HERE, "engines", "dompdf.php"), src, out]
    if engine == "wkhtmltopdf":
        return ["wkhtmltopdf", "-q", "--enable-local-file-access", "--page-size", "A4", src, out]
    if engine == "chromium":
        return [chromium(), "--headless", "--disable-gpu", "--no-sandbox", "--no-pdf-header-footer",
                "--allow-file-access-from-files", f"--print-to-pdf={out}", "file://" + src]
    raise SystemExit(f"unknown engine {engine}")


def available(engine):
    return {
        "wkhtmltopdf": shutil.which("wkhtmltopdf") is not None,
        "chromium": chromium() is not None,
        "dompdf": os.path.exists(os.path.join(HERE, "engines", "vendor", "autoload.php")),
    }.get(engine, True)


def _protect_harness_from_oom():
    """Linux: make the kernel's OOM killer pick the engine, not this harness.
    Under a container memory limit the harness is otherwise a likely victim
    (and as PID 1 its death ends the whole run)."""
    try:
        with open("/proc/self/oom_score_adj", "w") as f:
            f.write("-1000")
    except OSError:
        pass


def _engine_oom_score():
    try:
        with open("/proc/self/oom_score_adj", "w") as f:
            f.write("0")
    except OSError:
        pass


def run_once(engine, doc, timeout):
    """Run one render; return metrics. RSS comes from wait4() (the direct child)
    plus, for native-*, the renderer's own getrusage() report."""
    out = tempfile.mktemp(suffix=".pdf", prefix="bench-")
    cmd = command(engine, doc, out)
    start = time.perf_counter()
    proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, preexec_fn=_engine_oom_score)
    deadline = start + timeout
    status = rusage = None
    while True:
        pid, status, rusage = os.wait4(proc.pid, os.WNOHANG)
        if pid:
            break
        if time.perf_counter() > deadline:
            proc.kill()
            os.wait4(proc.pid, 0)
            return {"error": f"timeout after {timeout}s"}
        time.sleep(0.005)
    wall = time.perf_counter() - start
    stdout = proc.stdout.read().decode(errors="replace")
    stderr = proc.stderr.read().decode(errors="replace")
    code = os.waitstatus_to_exitcode(status)
    if code != 0 or not os.path.exists(out):
        # Prefer the exception message over the tail of a stack trace.
        # PHP CLI prints fatal errors to stdout, so search both streams.
        msg = next((l for l in (stderr + "\n" + stdout).splitlines() if "Uncaught " in l or "Fatal error" in l), stderr.strip()[-300:])
        return {"error": f"exit {code}: {msg[:400]}"}
    rss_div = 1 if MACOS else 1 / 1024  # ru_maxrss: bytes on macOS, KiB on Linux
    proc_rss = rusage.ru_maxrss / rss_div
    m = {"wall_s": round(wall, 3), "cpu_s": round(rusage.ru_utime + rusage.ru_stime, 3), "bytes": os.path.getsize(out)}
    report = next((json.loads(l) for l in reversed(stdout.strip().splitlines()) if l.startswith("{")), {})
    if engine.startswith("native"):
        # Not proc_rss: wait4()'s ru_maxrss is the max over PHP *and* its reaped
        # renderer child, which would count the renderer twice in the total.
        m["php_rss_mb"] = round(report.get("php_self_rss_bytes", 0) / 2**20, 1)
        m["php_peak_mb"] = round(report.get("php_peak_bytes", 0) / 2**20, 1)
        m["native_rss_mb"] = round(report.get("native_peak_rss_bytes", 0) / 2**20, 1)
        m["total_rss_mb"] = round(m["php_rss_mb"] + m["native_rss_mb"], 1)
    elif engine == "dompdf":
        m["php_rss_mb"] = round(proc_rss / 2**20, 1)
        m["php_peak_mb"] = round(report.get("php_peak_bytes", 0) / 2**20, 1)
        m["total_rss_mb"] = m["php_rss_mb"]
    else:
        m["native_rss_mb"] = round(proc_rss / 2**20, 1)
        m["total_rss_mb"] = m["native_rss_mb"]
        if engine == "chromium":
            m["note"] = "RSS of the browser main process only (child processes not included)"
    m.update(validate(out, doc))
    os.unlink(out)
    return m


def validate(path, doc):
    try:
        import pymupdf
    except ImportError:
        return {"validated": False}
    d = pymupdf.open(path)
    ids, hdr = [], 0
    for page in d:
        t = page.get_text()
        ids += [int(x) for x in re.findall(r"INV-(\d{7})", t)]
        hdr += ("Invoice Number" in t) or ("Invoice\n" in t and doc.startswith("report"))
    expected = 0
    if doc.startswith("table_"):
        expected = int(doc.split("_")[1]) * 40
    elif doc.startswith("report_"):
        expected = int(doc.split("_")[1]) * 25
    res = {"pages": len(d)}
    if expected:
        uniq = set(ids)
        res.update({
            "rows_expected": expected,
            "rows_missing": len(set(range(1, expected + 1)) - uniq),
            "rows_duplicated": len(ids) - len(uniq),
            "rows_in_order": ids == sorted(ids),
            "header_pages": hdr,
        })
    return res


def bench(args):
    results = []
    for doc in args.docs:
        for engine in args.engines:
            if engine == "native-table" and not doc.startswith("table_"):
                continue
            family = doc.split("_")[0]
            if (engine, family) in args.skip:
                results.append({"engine": engine, "doc": doc, "error": "skipped: a smaller document of this family timed out"})
                print(summary_line(results[-1]), flush=True)
                continue
            if not available(engine):
                results.append({"engine": engine, "doc": doc, "error": "not installed"})
                continue
            runs = [run_once(engine, doc, args.timeout) for _ in range(args.repeat)]
            ok = [r for r in runs if "error" not in r]
            entry = {"engine": engine, "doc": doc, "runs": runs}
            if ok:
                entry["cold_wall_s"] = ok[0]["wall_s"]
                warm = ok[1:] or ok
                entry["warm_wall_s"] = round(statistics.median(r["wall_s"] for r in warm), 3)
                entry["cpu_s"] = round(statistics.median(r["cpu_s"] for r in warm), 3)
                # Memory: worst run. Output facts: from the last run (identical across runs).
                for k in ("php_peak_mb", "php_rss_mb", "native_rss_mb", "total_rss_mb"):
                    if k in ok[-1]:
                        entry[k] = max(r[k] for r in ok)
                for k in ("bytes", "pages", "rows_expected", "rows_missing", "rows_duplicated", "rows_in_order", "header_pages", "note"):
                    if k in ok[-1]:
                        entry[k] = ok[-1][k]
            else:
                entry["error"] = runs[0]["error"]
            print(summary_line(entry), flush=True)
            results.append(entry)
            args.save(results)
            if "error" in entry and "timeout" in entry["error"]:
                # Larger documents of the same family would time out too.
                args.skip.add((engine, doc.split("_")[0]))
    return results


def concurrency(args):
    results = []
    for engine in args.engines:
        for doc in args.docs:
            for k in args.concurrency:
                n = max(k * 4, 8)
                start = time.perf_counter()
                with ThreadPoolExecutor(max_workers=k) as pool:
                    runs = list(pool.map(lambda _: run_once(engine, doc, args.timeout), range(n)))
                wall = time.perf_counter() - start
                errors = [r["error"] for r in runs if "error" in r]
                entry = {"engine": engine, "doc": doc, "parallel": k, "renders": n, "wall_s": round(wall, 2),
                         "docs_per_s": round((n - len(errors)) / wall, 2), "errors": errors[:3],
                         "max_total_rss_mb": max((r.get("total_rss_mb", 0) for r in runs), default=0)}
                print(json.dumps(entry), flush=True)
                results.append(entry)
                args.save(results)
    return results


def summary_line(e):
    if "error" in e:
        return f"{e['engine']:<13} {e['doc']:<11} ERROR {e['error']}"
    rows = f" missing={e.get('rows_missing')} dup={e.get('rows_duplicated')}" if "rows_missing" in e else ""
    return (f"{e['engine']:<13} {e['doc']:<11} pages={e.get('pages'):<5} warm={e['warm_wall_s']:>8.3f}s "
            f"cold={e['cold_wall_s']:>8.3f}s cpu={e.get('cpu_s')}s total_rss={e.get('total_rss_mb')}MB "
            f"php_peak={e.get('php_peak_mb', '-')}MB size={e.get('bytes', 0) // 1024}KB{rows}")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--engines", default="native-html,native-table,dompdf,wkhtmltopdf,chromium")
    ap.add_argument("--docs", default="invoice,table_1,table_10,table_100,report_1,report_10")
    ap.add_argument("--repeat", type=int, default=3)
    ap.add_argument("--timeout", type=int, default=600)
    ap.add_argument("--concurrency", default="")
    ap.add_argument("--label", default="")
    ap.add_argument("--out", default=os.path.join(HERE, "results"))
    args = ap.parse_args()
    args.engines = args.engines.split(",")
    args.docs = args.docs.split(",")
    args.skip = set()
    args.concurrency = [int(x) for x in args.concurrency.split(",") if x]

    meta = {
        "date": time.strftime("%Y-%m-%dT%H:%M:%S"),
        "label": args.label,
        "machine": platform.machine(),
        "system": platform.platform(),
        "cpus": os.cpu_count(),
        "php": subprocess.run(["php", "-r", "echo PHP_VERSION;"], capture_output=True, text=True).stdout,
        "native_pdf": subprocess.run([os.path.join(ROOT, "native/target/release/native-pdf"), "version"], capture_output=True, text=True).stdout.strip(),
        "wkhtmltopdf": subprocess.run(["wkhtmltopdf", "--version"], capture_output=True, text=True).stdout.strip() if shutil.which("wkhtmltopdf") else None,
        "threads": os.environ.get("NATIVE_PDF_THREADS", "2"),
    }
    os.makedirs(args.out, exist_ok=True)
    name = f"{time.strftime('%Y%m%d-%H%M%S')}-{platform.machine()}{('-' + args.label) if args.label else ''}.json"
    path = os.path.join(args.out, name)

    def save(results, complete=False):
        # Written after every document, so a crash keeps everything measured so far.
        meta["complete"] = complete
        with open(path + ".tmp", "w") as f:
            json.dump({"meta": meta, "results": results}, f, indent=2)
        os.replace(path + ".tmp", path)

    args.save = save
    _protect_harness_from_oom()
    results = concurrency(args) if args.concurrency else bench(args)
    save(results, complete=True)
    print(f"\nwritten {path}")


if __name__ == "__main__":
    main()
