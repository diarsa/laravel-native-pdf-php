#!/usr/bin/env python3
"""Render Markdown tables from benchmark result files (no hand-copied numbers).

  python3 benchmarks/report.py benchmarks/results/*.json

When several files contain the same (engine, doc), the newest file wins.
"""
import json
import sys

ENGINES = ["native-table", "native-html", "dompdf", "wkhtmltopdf", "chromium"]
LABEL = {"native-table": "native-pdf table mode", "native-html": "native-pdf HTML mode", "dompdf": "DomPDF 3.1",
         "wkhtmltopdf": "wkhtmltopdf 0.12.6", "chromium": "Chromium (headless)"}


def load(paths):
    best, metas, conc = {}, [], {}
    for path in sorted(paths):
        data = json.load(open(path))
        metas.append(data["meta"])
        for r in data["results"]:
            if "parallel" in r:
                conc[(r["engine"], r["doc"], r["parallel"])] = r
            else:
                best[(r["engine"], r["doc"])] = r
    return best, metas, conc


def cell(r):
    if r is None:
        return "—"
    if "error" in r:
        e = r["error"]
        if "32000 rows" in e or "32,000" in e or "single HTML table" in e or "LimitExceeded" in e:
            return "refused (>32k rows in one `<table>`)"
        if e.startswith("exit -9") or "SIGKILL" in e or "ran out of memory" in e or "memory allocation of" in e:
            return "out of memory (killed)"
        if e.startswith("timeout"):
            return f"timeout (>{e.split()[-1]})"
        if e.startswith("skipped"):
            return "not run (smaller doc timed out)"
        if e.startswith("exit 0"):
            return "failed (no PDF written)"
        if e == "not installed":
            return "not installed"
        if "exit code 137" in e or "OOM killer" in e:
            return "killed (container memory limit)"
        if "memory_limit" in e or "ran out of memory" in e:
            return "refused (max_memory_mb)"
        return "failed"
    t = r["warm_wall_s"]
    mem = r.get("total_rss_mb")
    ok = ""
    if r.get("rows_missing") or r.get("rows_duplicated"):
        bad = []
        if r.get("rows_missing"):
            bad.append(f"{r['rows_missing']} rows missing")
        if r.get("rows_duplicated"):
            bad.append(f"{r['rows_duplicated']} rows duplicated")
        ok = " ⚠ " + ", ".join(bad)
    return f"{t:.2f} s · {mem:.0f} MB · {r['pages']} p{ok}"


def table(best, docs):
    lines = ["| Engine | " + " | ".join(docs) + " |", "|---|" + "---|" * len(docs)]
    for e in ENGINES:
        if not any((e, d) in best for d in docs):
            continue
        lines.append(f"| {LABEL[e]} | " + " | ".join(cell(best.get((e, d))) for d in docs) + " |")
    return "\n".join(lines)


def main():
    best, metas, conc = load(sys.argv[1:])
    m = metas[-1]
    try:
        v = json.loads(m["native_pdf"])
        native = f"native-pdf {v['version']} ({v['html_engine']}, {v['table_engine']})"
    except (ValueError, KeyError, TypeError):
        native = m["native_pdf"]
    print(f"Measured {m['date'][:10]} on {m['system']} ({m['cpus']} CPUs) · PHP {m['php']} · {native} · "
          f"{m['threads']} renderer threads.\n\nCell = median warm wall time · peak memory (PHP + renderer process) · pages produced.\n")
    print(table(best, ["invoice", "table_10", "table_100", "table_500", "table_1000", "table_5000"]))
    print()
    print(table(best, ["report_1", "report_10", "report_100", "report_500", "report_1000"]))
    if conc:
        print("\nThroughput, one-page invoice (documents per second):\n")
        ks = sorted({k[2] for k in conc})
        print("| Engine | " + " | ".join(f"{k} parallel" for k in ks) + " |")
        print("|---|" + "---|" * len(ks))
        for e in ENGINES:
            if any((e, "invoice", k) in conc for k in ks):
                print(f"| {LABEL[e]} | " + " | ".join(str(conc.get((e, "invoice", k), {}).get("docs_per_s", "—")) for k in ks) + " |")


if __name__ == "__main__":
    main()
