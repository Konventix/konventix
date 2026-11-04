#!/usr/bin/env bash
# Live HTML check: modulepreload tags, HTML size and Link header per page.
# Usage: measure.sh <label> <base-url> <page>...
#   measure.sh staging https://staging.example.org / /login /help
# Files land in $PERF_OUT (default ./perf-out), named <label><page>.html/.hdr.
set -euo pipefail
L=${1:?label}; B=${2:?base url}; shift 2
OUT=${PERF_OUT:-./perf-out}
mkdir -p "$OUT"
for p in "$@"; do
  n=$(echo "$p" | tr '/?=&' '____')
  f=$OUT/$L$n.html; h=$OUT/$L$n.hdr
  code=$(curl -s -o "$f" -D "$h" -w "%{http_code}" --max-time 20 "$B$p")
  tags=$(grep -o 'rel="modulepreload"' "$f" | wc -l)
  css=$(grep -o 'rel="stylesheet"' "$f" | wc -l)
  size=$(wc -c < "$f")
  gz=$(gzip -c "$f" | wc -c)
  link=$(grep -i '^link:' "$h" | wc -c || true)
  linkn=$(grep -i '^link:' "$h" | tr ',' '\n' | grep -c modulepreload || true)
  printf "%-8s %-28s %s tags=%-4s css=%-3s html=%-7s gz=%-6s linkhdr=%-6s (%s preloads)\n" "$L" "$p" "$code" "$tags" "$css" "$size" "$gz" "$link" "$linkn"
done
