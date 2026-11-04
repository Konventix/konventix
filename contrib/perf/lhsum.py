#!/usr/bin/env python3
"""Median Lighthouse numbers per page from the JSON files lh.sh wrote.

Usage: lhsum.py <dir-with-json>
"""
import collections
import glob
import json
import os
import statistics
import sys

D = sys.argv[1] if len(sys.argv) > 1 else "perf-lh"
runs = collections.defaultdict(list)
for f in sorted(glob.glob(D + "/*.json")):
    j = json.load(open(f))
    a = j["audits"]
    key = os.path.basename(f).rsplit("-", 1)[0]
    if j.get("runtimeError"):
        print(key, "ERROR", j["runtimeError"].get("code"))
        continue
    runs[key].append((
        j["categories"]["performance"]["score"] * 100,
        a["first-contentful-paint"]["numericValue"],
        a["largest-contentful-paint"]["numericValue"],
        a["total-blocking-time"]["numericValue"],
        a["total-byte-weight"]["numericValue"],
        len(a["network-requests"]["details"]["items"]),
        (a.get("unused-javascript", {}).get("details", {}) or {}).get("overallSavingsBytes", 0),
    ))
print(f"{'page':28s} n  score  FCP ms  LCP ms  TBT ms  bytes KB  requests  unused JS KB (medians)")
for k, v in runs.items():
    def md(i):
        return statistics.median(x[i] for x in v)
    print(
        f"{k:28s} {len(v)}  {md(0):5.0f}  {md(1):6.0f}  {md(2):6.0f}  {md(3):6.0f}  "
        f"{md(4) / 1024:8.0f}  {md(5):8.0f}  {md(6) / 1024:8.0f}"
    )
