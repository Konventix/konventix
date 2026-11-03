<?php

declare(strict_types=1);

use Konventix\Platform\Modules\InertiaPageChunk;

it('names exactly the shell chunks a page wears (#460)', function (string $component, array $expected): void {
    expect(InertiaPageChunk::layoutPaths($component))->toBe($expected);
})->with([
    'console' => ['admin/orders/Index', ['resources/js/layouts/AdminLayout.vue']],
    'auth' => ['auth/Login', ['resources/js/layouts/AuthLayout.vue']],
    'settings' => ['settings/Index', ['resources/js/layouts/AppTopbarLayout.vue', 'resources/js/layouts/settings/Layout.vue']],
    'brand page' => ['Welcome', ['resources/js/layouts/AppTopbarLayout.vue']],
]);

it('only names layout files that exist', function (): void {
    foreach (['admin/x', 'auth/x', 'settings/x', 'Welcome'] as $component) {
        foreach (InertiaPageChunk::layoutPaths($component) as $path) {
            expect(is_file(base_path($path)))->toBeTrue($path);
        }
    }
});
