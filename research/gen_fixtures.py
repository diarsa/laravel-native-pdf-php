"""Generate deterministic HTML fixtures for engine evaluation.
table_N.html: a single table with ~N*40 rows and a <thead> (tests pagination + repeated headers).
invoice.html: one-page invoice with mixed layout.
"""
import sys, os, random
out = sys.argv[1]
os.makedirs(out, exist_ok=True)
CSS = """
@page { size: A4; margin: 15mm; }
body { font-family: sans-serif; font-size: 10pt; color: #222; }
h1 { font-size: 18pt; margin: 0 0 8px 0; }
table { width: 100%; border-collapse: collapse; }
th { background: #1f3a5f; color: #fff; text-align: left; padding: 4px; }
td { border-bottom: 1px solid #ddd; padding: 3px 4px; }
td.num { text-align: right; }
tr { break-inside: avoid; }
"""
def table(pages):
    random.seed(42)
    rows = []
    for i in range(1, pages * 40 + 1):
        rows.append(f"<tr><td>INV-{i:07d}</td><td>Customer {random.randint(1,9999)} Ltd. Ünïcødé</td><td class=num>{random.randint(100,999999)/100:.2f}</td><td>{random.choice(['paid','open','overdue'])}</td></tr>")
    return f"""<!DOCTYPE html><html><head><meta charset="utf-8"><style>{CSS}</style></head><body>
<h1>Invoice report</h1>
<table><thead><tr><th>Invoice Number</th><th>Customer</th><th>Amount</th><th>Status</th></tr></thead>
<tbody>{''.join(rows)}</tbody></table></body></html>"""
for p in [1, 10, 100, 500, 1000, 5000]:
    open(f"{out}/table_{p}.html", "w").write(table(p))
inv = f"""<!DOCTYPE html><html><head><meta charset="utf-8"><style>{CSS}
.hdr {{ display: flex; justify-content: space-between; }}
.box {{ border: 1px solid #ccc; padding: 8px; width: 45%; }}
.total {{ font-size: 14pt; font-weight: bold; text-align: right; margin-top: 12px; }}
</style></head><body>
<div class=hdr><div><h1>INVOICE #2026-0042</h1><p>Issued: 2026-12-14</p></div><div style="text-align:right"><b>Acme GmbH</b><br>Musterstraße 1<br>10115 Berlin</div></div>
<div class=hdr style="margin-top:16px"><div class=box><b>Bill to</b><br>PT Sumber Contoh<br>Jl. Merdeka 10, Jakarta</div><div class=box><b>Ship to</b><br>Same as billing</div></div>
<table style="margin-top:16px"><thead><tr><th>Item</th><th>Qty</th><th>Unit</th><th>Total</th></tr></thead><tbody>
{''.join(f'<tr><td>Service item {i} — consulting</td><td class=num>{i}</td><td class=num>{i*12.5:.2f}</td><td class=num>{i*i*12.5:.2f}</td></tr>' for i in range(1,16))}
</tbody></table><div class=total>Total: EUR 15,500.00</div>
<p style="margin-top:24px;font-size:8pt;color:#666">Thank you for your business. Payment due within 30 days.</p></body></html>"""
open(f"{out}/invoice.html", "w").write(inv)
