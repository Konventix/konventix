<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Rules\VisibleBrand;

/*
 * A brand user never reaches a sibling brand of the same operator (#163,
 * design §4): not through a route-bound `{brand}` and not through a
 * `brand_id` input.
 */

function visibleBrandFixture(): array
{
    [$operator, $admin] = operatorWithAdmin();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-b']);
    app(OperatorContext::class)->set($operator);

    return [$operator, $admin, $a, $b];
}

it('passes the active brand and fails a sibling, even a held one', function (): void {
    [$operator, , $a, $b] = visibleBrandFixture();
    $user = brandConsoleUser($a);
    brandConsoleUser($b, ['platform.access-admin'], $user);
    app(ConsoleScope::class)->resolve($operator, $user);
    app(ConsoleScope::class)->activate($a->getKey());

    expect(validator(['brand_id' => $a->getKey()], ['brand_id' => [new VisibleBrand]])->passes())->toBeTrue()
        ->and(validator(['brand_id' => $b->getKey()], ['brand_id' => [new VisibleBrand]])->passes())->toBeFalse();
});

it('passes any of the operator\'s brands for an operator user and fails a foreign one', function (): void {
    [$operator, $admin, $a, $b] = visibleBrandFixture();
    $foreign = Brand::factory()->create(['slug' => 'vb-foreign', 'operator_id' => Operator::factory()]);
    app(ConsoleScope::class)->resolve($operator, $admin);

    expect(validator(['brand_id' => $b->getKey()], ['brand_id' => [new VisibleBrand]])->passes())->toBeTrue()
        ->and(validator(['brand_id' => $foreign->getKey()], ['brand_id' => [new VisibleBrand]])->passes())->toBeFalse();
});

it('404s a brand user opening a sibling brand\'s settings page', function (): void {
    [, , $a, $b] = visibleBrandFixture();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.view-brands']);

    $this->actingAs($user)->get("http://admin.op.test/admin/brands/{$b->getKey()}/edit")->assertNotFound();
    $this->actingAs($user)->get("http://admin.op.test/admin/brands/{$a->getKey()}/edit")->assertOk();
});

it('404s a brand user opening a sibling brand\'s theme', function (): void {
    [, , $a, $b] = visibleBrandFixture();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-brand-theme']);

    $this->actingAs($user)->get("http://admin.op.test/admin/brands/{$b->getKey()}/theme")->assertNotFound();
});

it('refuses a brand user creating a page under a sibling brand', function (): void {
    [, , $a, $b] = visibleBrandFixture();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-static-pages']);

    // Pinned regression: Task 6b already routes the store through
    // `ConsoleScope::brand()`. The input is camelCase (CreateStaticPageData).
    $this->actingAs($user)
        ->from('http://admin.op.test/admin/pages')
        ->post('http://admin.op.test/admin/pages', ['brandId' => $b->getKey(), 'title' => 'Leak', 'slug' => 'leak'])
        ->assertSessionHasErrors('brandId');
});

it('refuses a brand user uploading media under a sibling brand', function (): void {
    Storage::fake('media');
    [, , $a, $b] = visibleBrandFixture();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-media']);

    $this->actingAs($user)
        ->from('http://admin.op.test/admin/media')
        ->post('http://admin.op.test/admin/media', [
            'brand_id' => $b->getKey(),
            'file' => UploadedFile::fake()->image('logo.png'),
        ])
        ->assertSessionHasErrors('brand_id');
});

it('refuses a brand user saving a sibling brand\'s menu', function (): void {
    [, , $a, $b] = visibleBrandFixture();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-brand-menu']);

    $this->actingAs($user)
        ->from('http://admin.op.test/admin/menu')
        ->put('http://admin.op.test/admin/menu', ['brandId' => $b->getKey(), 'items' => []])
        ->assertSessionHasErrors('brandId');
});

it('refuses a brand user saving a sibling brand\'s footer links or columns', function (): void {
    [, , $a, $b] = visibleBrandFixture();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-footer-links']);

    $this->actingAs($user)
        ->from('http://admin.op.test/admin/settings/footer')
        ->put('http://admin.op.test/admin/settings/footer', ['brandId' => $b->getKey(), 'links' => []])
        ->assertSessionHasErrors('brandId');

    $this->actingAs($user)
        ->from('http://admin.op.test/admin/settings/footer')
        ->put('http://admin.op.test/admin/settings/footer/columns', ['brandId' => $b->getKey(), 'columns' => []])
        ->assertSessionHasErrors('brandId');
});

it('refuses a brand user replacing the operator-wide footer, which an operator user may', function (): void {
    // operatorWithAdmin() grants every capability that exists at the time.
    PermissionModel::query()->firstOrCreate(['name' => 'platform.manage-footer-links', 'guard_name' => 'web']);
    [$operator, $admin, $a] = visibleBrandFixture();
    FooterLink::factory()->create(['operator_id' => $operator->getKey()]);
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-footer-links']);

    $this->actingAs($user)->put('http://admin.op.test/admin/settings/footer', ['brandId' => null, 'links' => []])->assertForbidden();
    $this->actingAs($user)->put('http://admin.op.test/admin/settings/footer/columns', ['brandId' => null, 'columns' => []])->assertForbidden();

    expect(FooterLink::query()->where('operator_id', $operator->getKey())->count())->toBe(1);

    $this->actingAs($admin)->put('http://admin.op.test/admin/settings/footer', ['brandId' => null, 'links' => []])->assertRedirect();
    $this->actingAs($admin)->put('http://admin.op.test/admin/settings/footer/columns', ['brandId' => null, 'columns' => []])->assertRedirect();

    expect(FooterLink::query()->where('operator_id', $operator->getKey())->count())->toBe(0)
        ->and(FooterColumn::query()->where('operator_id', $operator->getKey())->count())->toBe(0);
});
