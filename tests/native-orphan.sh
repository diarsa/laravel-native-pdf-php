#!/usr/bin/env bash
# Verifies the native process exits on its own when its parent dies mid-render
# (orphan protection) and that --timeout-seconds is enforced natively.
set -euo pipefail
BIN=${1:-"$(dirname "$0")/../native/target/release/native-pdf"}
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

# 1. Parent dies while stdin stays open (held by a separate "holder" process),
#    so only the parent-death watchdog can end the renderer.
python3 - "$BIN" "$TMP" <<'PY' &
import os, subprocess, sys, time
binary, tmp = sys.argv[1], sys.argv[2]
r, w = os.pipe()
holder = subprocess.Popen(["sleep", "30"], pass_fds=[w])
child = subprocess.Popen([binary, "table", "-o", f"{tmp}/a.pdf"], stdin=r, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
open(f"{tmp}/pids", "w").write(f"{child.pid} {holder.pid} {os.getpid()}\n")
time.sleep(60)
PY
for i in $(seq 1 50); do [ -s "$TMP/pids" ] && break; sleep 0.1; done
read -r PID HOLDER PARENT < "$TMP/pids"
kill -0 "$PID" || { echo "FAIL: renderer did not start"; exit 1; }
kill -9 "$PARENT"
for i in $(seq 1 30); do
  kill -0 "$PID" 2>/dev/null || break
  sleep 0.1
done
kill "$HOLDER" 2>/dev/null || true
if kill -0 "$PID" 2>/dev/null; then echo "FAIL: orphaned renderer $PID still running"; kill -9 "$PID"; exit 1; fi
echo "renderer exited after its parent was SIGKILLed: ok"

# 2. Native wall-clock limit.
start=$(date +%s)
set +e
"$BIN" table -o "$TMP/b.pdf" --timeout-seconds 1 < <(sleep 30) >/dev/null 2>"$TMP/err"
rc=$?
set -e
elapsed=$(( $(date +%s) - start ))
grep -q '"code":"timeout"' "$TMP/err" && [ "$rc" = 9 ] && [ "$elapsed" -le 5 ] && echo "native timeout enforced (${elapsed}s, exit $rc): ok" || { echo "FAIL: timeout rc=$rc elapsed=$elapsed $(cat "$TMP/err")"; exit 1; }
