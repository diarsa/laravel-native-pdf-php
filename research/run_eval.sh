#!/usr/bin/env bash
# Usage: run_eval.sh <engine> <fixture-name> ; engines: fulgur ironpress wkhtmltopdf dompdf
set -u
R=$(cd "$(dirname "$0")" && pwd)
ENG=$1; FX=$2; IN=$R/fixtures/$FX.html; OUT=$R/out/$ENG-$FX.pdf; mkdir -p $R/out
PY=${PY:-python3}
case $ENG in
  fulgur) CMD=("$R/engine-eval/target/release/fulgur_render" "$IN" "$OUT") ;;
  native) CMD=("$R/../native/target/release/native-pdf" html -i "$IN" -o "$OUT") ;;
  ironpress) CMD=("$R/engine-eval/target/release/ironpress_render" "$IN" "$OUT") ;;
  wkhtmltopdf) CMD=(wkhtmltopdf -q --page-size A4 "$IN" "$OUT") ;;
  dompdf) CMD=(php -d memory_limit=-1 "$R/dompdf/render.php" "$IN" "$OUT") ;;
esac
start=$(python3 -c 'import time;print(time.time())')
/usr/bin/time -l "${CMD[@]}" 2> $R/out/$ENG-$FX.time >/dev/null
rc=$?
end=$(python3 -c 'import time;print(time.time())')
rss=$(awk '/maximum resident set size/{print $1}' $R/out/$ENG-$FX.time)
pages=${FX#table_}; [[ $FX == table_* ]] && rows=$((pages*40)) || rows=0
v=$([ $rc -eq 0 ] && $PY $R/validate_pdf.py "$OUT" $rows 2>&1 | tail -1 || echo '{}')
size=$(stat -f%z "$OUT" 2>/dev/null || echo 0)
printf '%s\t%s\trc=%s\twall=%.2fs\trss=%.1fMB\tsize=%dKB\t%s\n' $ENG $FX $rc $(python3 -c "print($end-$start)") $(python3 -c "print(${rss:-0}/1048576)") $((size/1024)) "$v"
