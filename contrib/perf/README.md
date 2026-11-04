# contrib/perf: load-time measurement

Scripts behind the numbers in #460 and #653. They need no secrets; pass a base
URL or a local manifest. Outputs go to the working directory (`perf-out/`,
`perf-assets/`, `perf-lh/`), which you should not commit.

| Script | Question it answers | Input |
|---|---|---|
| `closure.py` | How many chunks does `@vite` preload for a page? | a `manifest.json` |
| `bytes.py` | How many JS bytes (raw, gzip) is that? | manifest + build dir or URL |
| `measure.sh` | What does a live page really send (preload tags, HTML size, `Link` header)? | base URL |
| `lh.sh` + `lhsum.py` | Lighthouse mobile, 3 runs, medians | URLs |

## Preload closure from the local build

```sh
npm run build
python3 contrib/perf/closure.py public/build/manifest.json \
    welcome auth/Login settings/Index admin/Dashboard admin/attendees/Index
python3 contrib/perf/bytes.py public/build/manifest.json public/build \
    welcome auth/Login settings/Index admin/Dashboard admin/attendees/Index
```

Pages are Inertia component names. The shell chunks per page come from
`app-modules/platform/src/Modules/inertia-layouts.json`, the same file
`InertiaPageChunk` uses, so the count equals the live `modulepreload` tags
(verified against staging for public pages). `bytes.py` also accepts a deployed
`https://host/build/` and the manifest downloaded from there.

`npm run layout:manifest-check` enforces the ceilings per layout (see
`contrib/check-layout-manifest.mjs`).

## Live pages

```sh
contrib/perf/measure.sh staging https://staging.example.org / /login /help
```

Prints status, `modulepreload` tags, stylesheet links, HTML size (raw and
gzip) and the `Link` header size with its number of preloads. Ingress buffers
are 32k, so the header must stay well below that.

## Lighthouse

```sh
LH_HOST_RULES='MAP staging.example.org 203.0.113.10' \
    contrib/perf/lh.sh perf-lh https://staging.example.org/ https://staging.example.org/login
python3 contrib/perf/lhsum.py perf-lh
```

Mobile preset (Lighthouse default), performance category only, `LH_RUNS`
runs (default 3) per URL; `lhsum.py` prints medians of score, FCP, LCP, TBT,
transfer weight, request count and unused JS.

**WSL trap:** snap Chromium under WSL cannot resolve DNS, so every page fails
or times out. Pass `--host-resolver-rules="MAP host ip"` inside
`--chrome-flags` (`lh.sh` does it from `LH_HOST_RULES`, one rule per host,
comma separated). Snap Chromium also writes only below `$HOME`, hence
`LH_TMP` defaults to `~/tmp-lh`. Also remember that from inside the office
range the VPN is on-link: measure the public face from outside it.

## Reading the numbers

- Preload count is a proxy: fewer chunks means fewer requests and a smaller
  `Link` header, but shared groups (`vendor-reka`, `wayfinder`,
  `moduleComponents`) trade requests for bytes. Look at both `closure.py` and
  `bytes.py`.
- Lighthouse variance on staging is a few points; use the median of 3.
