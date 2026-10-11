<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Content-Security-Policy (#399)
    |--------------------------------------------------------------------------
    |
    | `mode` is the instant rollback that needs no release:
    |
    |   enforce      the nonce-based policy is enforced (default).
    |   report-only  the same policy is only reported (Content-Security-Policy-
    |                Report-Only); the pre-#399 base policy stays enforced.
    |   off          only the pre-#399 base policy (framing, plugins, base
    |                URI, styles, fonts) — no script policy at all.
    |
    | `extra.*` are comma-separated source lists for origins an operator adds
    | on purpose (e.g. an analytics script host); they are appended verbatim
    | to the matching directive.
    */
    'csp' => [
        'mode' => env('CSP_MODE', 'enforce'),

        'report_uri' => '/csp-report',

        // The measurement for dropping style-src 'unsafe-inline': a second,
        // Report-Only header with a nonce-only style-src. Off by default — every
        // server-rendered style="" attribute violates it, one report each, and
        // that volume is not worth carrying in production. Switch it on for a
        // measurement; then only 1 in `strict_style_sample` requests carries it.
        'strict_style_report' => (bool) env('CSP_STRICT_STYLE_REPORT', false),
        'strict_style_sample' => max(1, (int) env('CSP_STRICT_STYLE_SAMPLE', 20)),

        'extra' => [
            'script' => env('CSP_EXTRA_SCRIPT_SRC', ''),
            'style' => env('CSP_EXTRA_STYLE_SRC', ''),
            'img' => env('CSP_EXTRA_IMG_SRC', ''),
            'connect' => env('CSP_EXTRA_CONNECT_SRC', ''),
            'frame' => env('CSP_EXTRA_FRAME_SRC', ''),
        ],

        // Local development only, read while the Vite dev server runs: the
        // Reverb endpoint the dev bundle was built with (VITE_REVERB_*).
        'dev_reverb' => [
            'host' => env('VITE_REVERB_HOST'),
            'port' => env('VITE_REVERB_PORT'),
            'scheme' => env('VITE_REVERB_SCHEME', 'http'),
        ],
    ],

];
