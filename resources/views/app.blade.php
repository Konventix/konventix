<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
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
        <style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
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

        {{-- Links a module adds to the head of its host's pages (e.g. Event's LAN Party Publishing discovery link). --}}
        @foreach (($headLinks ?? []) as $link)
            <link rel="{{ $link['rel'] }}" type="{{ $link['type'] }}" href="{{ $link['href'] }}" title="{{ $link['title'] }}">
        @endforeach

        @fonts

        {{-- Page chunk may live in the host or any module's pages dir (.ai/rules/resources.md). --}}
        @vite(array_values(array_filter([
            'resources/css/app.css',
            'resources/js/app.ts',
            \Konventix\Platform\Modules\InertiaPageChunk::path($page['component']),
            ...\Konventix\Platform\Modules\InertiaPageChunk::layoutPaths($page['component']),
        ])))

        {{--
            The brand's theme (ADR-0074, D-THM-08). `themeSelection` (shared by
            HandleInertiaRequests) lists the brand's selectable themes with
            their stylesheet files and, for a signed-in member, the stored
            choice. The server picks one (ThemeHeadScript::pickedStylesheetUrl,
            the mirror of resources/js/lib/themePicker.js) and renders it as a
            parser-created link, which blocks the first paint in every browser
            — a script-inserted one would not without `blocking="render"`.
            The inline script right after it falls back to the brand default
            on a load error (also one that happened before the script ran)
            and keeps the link in step on later visits. It stays after @vite
            like the token block it replaced, and the file's `html:root`
            selectors win against app.css wherever Vite puts its styles.
            Nothing on the admin host: the console keeps its fixed look
            (D-THM-10).
        --}}
        @php($themeSelection = \Konventix\Platform\Theming\ThemeHeadScript::selection($page['props']['themeSelection'] ?? null))
        @if ($themeSelection !== null)
            @php($themeStylesheet = \Konventix\Platform\Theming\ThemeHeadScript::pickedStylesheetUrl($themeSelection))
            @if ($themeStylesheet !== null)
                <link rel="stylesheet" id="konventix-theme" href="{{ $themeStylesheet }}">
            @endif
            <script type="application/json" id="konventix-theme-selection">{!! \Konventix\Platform\Theming\ThemeHeadScript::json($themeSelection) !!}</script>
            <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">{!! \Konventix\Platform\Theming\ThemeHeadScript::source() !!}</script>
        @endif
        {{--
            Plausible's tracker (#90, D-ANA-03), relayed through this host so
            the CSP stays 'self'. Only when the page says analytics is on for
            this brand (`analytics` is null on the console, off-instances and
            brands without a site); the init stub and the page views live in
            the app bundle (resources/js/lib/analytics.ts), because the CSP
            allows no inline script beyond the nonced ones here.
        --}}
        @if (($page['props']['analytics'] ?? null) !== null)
            <script defer src="/site/s.js" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}"></script>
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
