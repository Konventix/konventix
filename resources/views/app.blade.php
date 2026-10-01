<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color before app.css loads --}}
        <style>
            html {
                background-color: hsl(0 0% 100%);
            }

            html.dark {
                background-color: hsl(0 0% 3.9%);
            }
        </style>


        {{--
            The resolved brand's favicon when it has uploaded one, the bundled
            Konventix set otherwise (konventix-brand, assets/export/web: the
            SVG swaps Ink for Travertine under a dark colour scheme, the .ico
            carries 16/32/48 for browsers without SVG favicon support).
            `$brandIdentity` is shared by ResolveBrand; the null guard covers
            responses rendered before it runs (an early error page), which
            fall back to the bundled set. The manifest names Konventix and its
            icons, so it goes with the bundled set only: a brand that wears its
            own favicon is not offered a Konventix install.
        --}}
        @if (($brandIdentity->faviconUrl ?? null) !== null)
            <link rel="icon" href="{{ $brandIdentity->faviconUrl }}">
            <link rel="apple-touch-icon" href="{{ $brandIdentity->faviconUrl }}">
        @else
            <link rel="icon" href="/favicon.svg" type="image/svg+xml">
            <link rel="icon" href="/favicon.ico" sizes="16x16 32x32 48x48">
            <link rel="apple-touch-icon" href="/apple-touch-icon.png">
            <link rel="manifest" href="/manifest.json">
        @endif

        @fonts

        {{-- Page chunk may live in the host or any module's pages dir (.ai/rules/resources.md). --}}
        @vite(array_values(array_filter([
            'resources/css/app.css',
            'resources/js/app.ts',
            \Konventix\Platform\Modules\InertiaPageChunk::path($page['component']),
        ])))

        {{--
            The brand's theme (ADR-0074, D-THM-08). `themeSelection` (shared by
            HandleInertiaRequests) lists the brand's selectable themes with
            their stylesheet files and, for a signed-in member, the stored
            choice. The inline script — resources/js/lib/themePicker.js,
            inlined by ThemeHeadScript — picks one and inserts exactly one
            `<link>` before first paint, falling back to the brand default
            on a load error. It stays after @vite like the token block it
            replaced, and the file's `html:root` selectors win against
            app.css wherever Vite puts its styles. Nothing on the admin host:
            the console keeps its fixed look (D-THM-10).
        --}}
        @php($themeSelection = \Konventix\Platform\Theming\ThemeHeadScript::selection($page['props']['themeSelection'] ?? null))
        @if ($themeSelection !== null)
            <script type="application/json" id="konventix-theme-selection">{!! \Konventix\Platform\Theming\ThemeHeadScript::json($themeSelection) !!}</script>
            <script>{!! \Konventix\Platform\Theming\ThemeHeadScript::source() !!}</script>
            @php($defaultThemeStylesheet = \Konventix\Platform\Theming\ThemeHeadScript::defaultStylesheetUrl($themeSelection))
            @if ($defaultThemeStylesheet !== null)
                <noscript><link rel="stylesheet" href="{{ $defaultThemeStylesheet }}"></noscript>
            @endif
        @endif
        <x-inertia::head>
            {{-- The brand's name, not the deployment's: a visitor on a brand
                 host never sees the operator's application name (ADR-0001). --}}
            <title>{{ $brandIdentity->name ?? config('app.name', 'Konventix') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
