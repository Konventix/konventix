<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Server Side Rendering
    |--------------------------------------------------------------------------
    |
    | These options configures if and how Inertia uses Server Side Rendering
    | to pre-render each initial request made to your application's pages
    | so that server rendered HTML is delivered for the user's browser.
    |
    | See: https://inertiajs.com/server-side-rendering
    |
    */

    'ssr' => [

        // Defaults keep the dev behavior (ADR-0049 §6); a deployment that
        // runs no SSR process sets INERTIA_SSR_ENABLED=false, and one that
        // runs the ssr role points INERTIA_SSR_URL at its Service.
        'enabled' => env('INERTIA_SSR_ENABLED', true),
        'url' => env('INERTIA_SSR_URL', 'http://127.0.0.1:13714'),
        // The operator console stays with the browser (ADR-0049 amendment,
        // 2026-11-05). phpunit.xml turns it on: the sweep in DryRunTest renders
        // every console screen through SSR, which keeps them from breaking there.
        'console' => (bool) env('INERTIA_SSR_CONSOLE', false),
        // How long a visitor waits for the SSR process before the page falls
        // back to rendering in the browser (Konventix\Platform\Frontend\
        // BoundedSsrGateway, #653). A render takes tens to a few hundred ms;
        // Laravel's own defaults would be 10 s to connect and 30 s in all.
        'connect_timeout' => (float) env('INERTIA_SSR_CONNECT_TIMEOUT', 0.5),
        'timeout' => (float) env('INERTIA_SSR_TIMEOUT', 2.0),
        // 'bundle' => base_path('bootstrap/ssr/ssr.mjs'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | These options configure how Inertia discovers page components on the
    | filesystem. The paths and extensions are used to locate components
    | when rendering responses and during testing assertions.
    |
    */

    'pages' => [

        // Pages resolve from the host AND every module's pages directory
        // (.ai/rules/resources.md; client-side mirror in resources/js/app.ts,
        // server-side chunk preload in Platform's InertiaPageChunk). glob()
        // is evaluated once per config build — a new module lands with a
        // deploy, which rebuilds the config cache anyway.
        'paths' => [
            resource_path('js/pages'),
            ...glob(base_path('app-modules/*/resources/js/pages'), GLOB_ONLYDIR) ?: [],
        ],

        'extensions' => [
            'js',
            'jsx',
            'svelte',
            'ts',
            'tsx',
            'vue',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Testing
    |--------------------------------------------------------------------------
    |
    | The values described here are used to locate Inertia components on the
    | filesystem. For instance, when using `assertInertia`, the assertion
    | attempts to locate the component as a file relative to the paths.
    |
    */

    'testing' => [

        'ensure_pages_exist' => true,

    ],

];
