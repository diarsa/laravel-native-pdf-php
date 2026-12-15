#!/usr/bin/env python3
"""Generate deterministic benchmark documents.

  table_<N>.html   one <table> with N*40 rows and a <thead> (pagination, repeated headers)
  table_<N>.ndjson the same rows for table mode (first line = spec)
  report_<N>.html  N mixed-layout sections: flexbox KPI cards, inline SVG chart,
                   PNG logo, custom font (Noto Serif), 25-row table, page break
  invoice.html     a typical one-page invoice

Row ids are INV-0000001.. so validators can check completeness/ordering.
Everything is seeded: the same files are produced on every machine.
"""
import json
import os
import random
import sys

OUT = sys.argv[1] if len(sys.argv) > 1 else os.path.dirname(os.path.abspath(__file__)) + "/out"
SIZES = [int(s) for s in (sys.argv[2].split(",") if len(sys.argv) > 2 else "1,10,100,500,1000,5000".split(","))]
ROWS_PER_PAGE = 40
os.makedirs(OUT, exist_ok=True)
HERE = os.path.dirname(os.path.abspath(__file__))

BASE_CSS = """
@page { size: A4; margin: 15mm; }
body { font-family: sans-serif; font-size: 10pt; color: #222; }
h1 { font-size: 18pt; margin: 0 0 8px 0; }
table { width: 100%; border-collapse: collapse; }
th { background: #1f3a5f; color: #fff; text-align: left; padding: 4px; }
td { border-bottom: 1px solid #ddd; padding: 3px 4px; }
td.num { text-align: right; }
tr { break-inside: avoid; }
"""
# @font-face for engines that support it (DomPDF, wkhtmltopdf, Chromium); native-pdf
# receives the same file via --font and matches the family name "Noto Serif".
FONT_FACE = """
@font-face { font-family: "Noto Serif"; src: url("fonts/NotoSerif-Regular.ttf"); font-weight: normal; }
@font-face { font-family: "Noto Serif"; src: url("fonts/NotoSerif-Bold.ttf"); font-weight: bold; }
"""
STATUSES = ["paid", "open", "overdue"]


def rows(n, seed=42):
    rnd = random.Random(seed)
    for i in range(1, n + 1):
        yield [f"INV-{i:07d}", f"Customer {rnd.randint(1, 9999)} Ltd. Ünïcødé", f"{rnd.randint(100, 999999) / 100:.2f}", rnd.choice(STATUSES)]


def table_html(pages):
    body = "".join(f"<tr><td>{a}</td><td>{b}</td><td class=num>{c}</td><td>{d}</td></tr>" for a, b, c, d in rows(pages * ROWS_PER_PAGE))
    return (f'<!DOCTYPE html><html><head><meta charset="utf-8"><style>{BASE_CSS}</style></head><body>'
            '<h1>Invoice report</h1><table><thead><tr><th>Invoice Number</th><th>Customer</th><th>Amount</th><th>Status</th>'
            f"</tr></thead><tbody>{body}</tbody></table></body></html>")


def table_ndjson(pages, path):
    spec = {"columns": [{"label": "Invoice Number"}, {"label": "Customer", "width": 2}, {"label": "Amount", "align": "right"}, {"label": "Status"}],
            "title": "Invoice report", "footer": {"right": "Page {page}"}}
    with open(path, "w") as f:
        f.write(json.dumps(spec) + "\n")
        for r in rows(pages * ROWS_PER_PAGE):
            f.write(json.dumps(r, ensure_ascii=False) + "\n")


def svg_chart(rnd):
    bars = "".join(f'<rect x="{10 + i * 38}" y="{120 - v}" width="28" height="{v}" fill="#{"1f3a5f" if i % 2 else "4a7ab0"}"/>' for i, v in enumerate(rnd.randint(20, 110) for _ in range(12)))
    return f'<svg xmlns="http://www.w3.org/2000/svg" width="470" height="130" viewBox="0 0 470 130"><line x1="5" y1="121" x2="465" y2="121" stroke="#999"/>{bars}</svg>'


def report_html(sections):
    rnd = random.Random(7)
    css = BASE_CSS + FONT_FACE + """
h1, h2, .serif { font-family: "Noto Serif", serif; }
.head { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #1f3a5f; padding-bottom: 6px; }
.cards { display: flex; gap: 8px; margin: 10px 0; }
.card { flex: 1; border: 1px solid #ccd; border-radius: 4px; padding: 6px; background: #f5f7fa; }
.card b { display: block; font-size: 14pt; }
.section { break-after: page; }
.note { font-size: 8pt; color: #666; font-style: italic; }
"""
    out = [f'<!DOCTYPE html><html><head><meta charset="utf-8"><style>{css}</style></head><body>']
    n = 0
    for s in range(1, sections + 1):
        cards = "".join(f'<div class="card">{k}<b>{rnd.randint(1000, 99999):,}</b></div>' for k in ("Revenue", "Costs", "Margin", "Customers"))
        trs = []
        for _ in range(25):
            n += 1
            trs.append(f"<tr><td>INV-{n:07d}</td><td>{rnd.choice(['Jakarta', 'Berlin', 'São Paulo', 'Kraków'])}</td><td class=num>{rnd.randint(100, 99999) / 100:.2f}</td></tr>")
        out.append(
            f'<div class="section"><div class="head"><h1>Section {s}: Regional report</h1><img src="img/logo.png" width="120" height="40"></div>'
            f'<div class="cards">{cards}</div>{svg_chart(rnd)}'
            f'<p class="serif">Quarterly commentary for section {s}. <b>Bold</b>, <i>italic</i> and Ünïcødé text — revenue grew {rnd.randint(1, 30)}% year over year.</p>'
            f'<table><thead><tr><th>Invoice</th><th>City</th><th>Amount</th></tr></thead><tbody>{"".join(trs)}</tbody></table>'
            f'<p class="note">Generated benchmark content.</p></div>')
    out.append("</body></html>")
    return "".join(out)


INVOICE = f"""<!DOCTYPE html><html><head><meta charset="utf-8"><style>{BASE_CSS}
.hdr {{ display: flex; justify-content: space-between; }}
.box {{ border: 1px solid #ccc; padding: 8px; width: 45%; }}
.total {{ font-size: 14pt; font-weight: bold; text-align: right; margin-top: 12px; }}
</style></head><body>
<div class=hdr><div><img src="img/logo.png" width="120" height="40"><h1>INVOICE #2026-0042</h1><p>Issued: 2026-12-14</p></div>
<div style="text-align:right"><b>Acme GmbH</b><br>Musterstraße 1<br>10115 Berlin</div></div>
<div class=hdr style="margin-top:16px"><div class=box><b>Bill to</b><br>PT Sumber Contoh<br>Jl. Merdeka 10, Jakarta</div><div class=box><b>Ship to</b><br>Same as billing</div></div>
<table style="margin-top:16px"><thead><tr><th>Item</th><th>Qty</th><th>Unit</th><th>Total</th></tr></thead><tbody>
{''.join(f'<tr><td>Service item {i} — consulting</td><td class=num>{i}</td><td class=num>{i * 12.5:.2f}</td><td class=num>{i * i * 12.5:.2f}</td></tr>' for i in range(1, 16))}
</tbody></table><div class=total>Total: EUR 15,500.00</div>
<p style="margin-top:24px;font-size:8pt;color:#666">Thank you for your business. Payment due within 30 days.</p></body></html>"""

if __name__ == "__main__":
    for d in ("fonts", "img"):
        link = os.path.join(OUT, d)
        if not os.path.exists(link):
            os.symlink(os.path.join(HERE, d), link)
    with open(f"{OUT}/invoice.html", "w") as f:
        f.write(INVOICE)
    for p in SIZES:
        with open(f"{OUT}/table_{p}.html", "w") as f:
            f.write(table_html(p))
        table_ndjson(p, f"{OUT}/table_{p}.ndjson")
        if p <= 1000:
            with open(f"{OUT}/report_{p}.html", "w") as f:
                f.write(report_html(p))
    print(f"fixtures written to {OUT}")
