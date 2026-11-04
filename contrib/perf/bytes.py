#!/usr/bin/env python3
"""JS bytes (raw and gzip) of each page's preload closure.

Usage: bytes.py <manifest.json> <build-dir-or-base-url> <page>...
  bytes.py public/build/manifest.json public/build welcome auth/Login
  bytes.py manifest.json https://staging.example.org/build/ welcome

The second argument is either the local build directory (where the chunk
files live) or the public URL of the build directory; URLs are downloaded
once into ./perf-assets/. The page list is as for closure.py.
"""
import concurrent.futures as cf
import gzip
import json
import os
import sys
import urllib.request

sys.path.insert(0, os.path.dirname(__file__))
from closure import page_closure  # noqa: E402


def read(source, name):
    if source.startswith(("http://", "https://")):
        cache = os.path.join("perf-assets", name.replace("/", "_"))
        if not os.path.exists(cache):
            os.makedirs("perf-assets", exist_ok=True)
            with urllib.request.urlopen(source.rstrip("/") + "/" + name, timeout=20) as r:
                open(cache, "wb").write(r.read())
        return open(cache, "rb").read()
    return open(os.path.join(source, name), "rb").read()


def main(argv):
    if len(argv) < 4:
        print(__doc__)
        return 2
    manifest = json.load(open(argv[1]))
    source = argv[2]
    for component in argv[3:]:
        _, seen, _ = page_closure(manifest, component)
        files = sorted({manifest[k]["file"] for k in seen})
        with cf.ThreadPoolExecutor(16) as ex:
            blobs = list(ex.map(lambda f: read(source, f), files))
        raw = sum(len(b) for b in blobs)
        gz = sum(len(gzip.compress(b, 6)) for b in blobs)
        print(
            f"{component:36s} chunks={len(files):4d} "
            f"js={raw / 1024:7.0f} KB  gz~{gz / 1024:6.0f} KB"
        )
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
