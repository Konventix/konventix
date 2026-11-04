#!/usr/bin/env bash
# Lighthouse, mobile preset, N runs per URL (default 3). Summarise with lhsum.py.
# Usage: lh.sh <out-dir> <url>...
#   LH_RUNS=3 LH_HOST_RULES='MAP example.org 203.0.113.10' lh.sh perf-lh https://example.org/ https://example.org/login
# Environment:
#   LH_BIN         lighthouse binary (default: lighthouse on PATH, else npx lighthouse)
#   CHROME_PATH    Chromium to use
#   LH_HOST_RULES  Chromium --host-resolver-rules value. WSL TRAP: snap Chromium
#                  cannot resolve DNS there; map every host to its IP here.
#   LH_TMP         scratch dir (default $HOME/tmp-lh; snap Chromium may only
#                  write below $HOME)
set -uo pipefail
OUT=${1:?out dir}; shift
RUNS=${LH_RUNS:-3}
TMP=${LH_TMP:-$HOME/tmp-lh}
mkdir -p "$OUT" "$TMP"
export TMPDIR=$TMP
if [ -n "${LH_BIN:-}" ]; then LH=("$LH_BIN"); elif command -v lighthouse >/dev/null; then LH=(lighthouse); else LH=(npx --yes lighthouse); fi
FLAGS='--headless=new --no-sandbox'
[ -n "${LH_HOST_RULES:-}" ] && FLAGS="$FLAGS --host-resolver-rules=\"$LH_HOST_RULES\""
for run in $(seq "$RUNS"); do
  for url in "$@"; do
    n=$(echo "$url" | sed 's#https\?://##; s#[/.]#_#g')
    "${LH[@]}" "$url" --quiet --only-categories=performance --output=json \
      --output-path="$TMP/$n-$run.json" --chrome-flags="$FLAGS" >/dev/null 2>&1
    cp "$TMP/$n-$run.json" "$OUT/" 2>/dev/null
    echo "$(date +%T) $n run $run done"
  done
done
