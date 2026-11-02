<?php

declare(strict_types=1);

namespace Konventix\Platform\Modules;

/**
 * Maps an Inertia component name to the source path Vite knows it by, for
 * the root template's eager `@vite` page-chunk preload. Pages resolve from
 * the host's `resources/js/pages` or any module's
 * `app-modules/<name>/resources/js/pages` (mirror of the client-side
 * resolver in resources/js/app.ts — the two must agree).
 *
 * Returns null for a component no source file matches; the template then
 * simply skips the preload and the client resolver reports the real error.
 */
class InertiaPageChunk
{
    public static function path(string $component): ?string
    {
        $host = "resources/js/pages/{$component}.vue";

        if (is_file(base_path($host))) {
            return $host;
        }

        $matches = glob(base_path("app-modules/*/resources/js/pages/{$component}.vue")) ?: [];

        if ($matches === []) {
            return null;
        }

        return ltrim(str_replace(base_path(), '', $matches[0]), '/');
    }

    /**
     * The shell chunks (#460) a page wears, mirror of `layoutKindFor` in
     * resources/js/app.ts. The client loads them on demand after the page
     * resolves; listing them in `@vite` as well lets the browser fetch them in
     * parallel with the page chunk instead of one round trip behind it, while
     * a page still preloads only its own shell rather than all four.
     *
     * @return list<string>
     */
    public static function layoutPaths(string $component): array
    {
        return match (true) {
            str_starts_with($component, 'admin/') => ['resources/js/layouts/AdminLayout.vue'],
            str_starts_with($component, 'auth/') => ['resources/js/layouts/AuthLayout.vue'],
            str_starts_with($component, 'settings/') => [
                'resources/js/layouts/AppTopbarLayout.vue',
                'resources/js/layouts/settings/Layout.vue',
            ],
            default => ['resources/js/layouts/AppTopbarLayout.vue'],
        };
    }
}
