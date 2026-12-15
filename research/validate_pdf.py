"""Validate a generated PDF: pages, row completeness (INV-xxxxxxx ids), header repetition."""
import sys, re, json
from pypdf import PdfReader
path, expected_rows = sys.argv[1], int(sys.argv[2])
r = PdfReader(path)
ids, hdr_pages = [], 0
for p in r.pages:
    t = p.extract_text() or ""
    ids += re.findall(r"INV-(\d{7})", t)
    if "Invoice Number" in t: hdr_pages += 1
s = set(ids)
missing = expected_rows - len(s & set(f"{i:07d}" for i in range(1, expected_rows + 1))) if expected_rows else 0
print(json.dumps({"pages": len(r.pages), "rows_found": len(ids), "unique": len(s), "missing": missing,
                  "duplicates": len(ids) - len(s), "header_pages": hdr_pages}))
