<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
});

it('answers 404 while no brand in scope runs FAQ and 403 without the capability', function (): void {
    [$operator, $admin] = faqConsoleOperator($this->brand);
    $stranger = brandConsoleUser($this->brand, ['platform.access-admin']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/faq")->assertNotFound();

    $this->activateModule('faq', $this->brand);

    $this->actingAs($stranger)->get("http://{$operator->admin_host}/admin/faq")->assertForbidden();
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/faq")->assertOk();
});

it('lists the categories of the brand in position order with their entry counts', function (): void {
    $this->activateModule('faq', $this->brand);
    faqCategory(['title' => 'B', 'slug' => 'b', 'position' => 1]);
    $a = faqCategory(['title' => 'A', 'slug' => 'a', 'position' => 0, 'published_at' => now()]);
    faqEntry($a, ['slug' => 'x']);
    faqEntry($a, ['slug' => 'y']);
    [$operator, $admin] = faqConsoleOperator($this->brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/faq")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/faq/Index')
            ->where('categories.0.title', 'A')->where('categories.0.entryCount', 2)->where('categories.0.published', true)
            ->where('categories.1.title', 'B')->where('categories.1.published', false));
});

it('creates, updates, publishes and deletes a category and an entry', function (): void {
    $this->activateModule('faq', $this->brand);
    [$operator, $admin] = faqConsoleOperator($this->brand);
    $base = "http://{$operator->admin_host}/admin/faq";

    $this->actingAs($admin)->post("{$base}/categories", ['brand_id' => $this->brand->getKey(), 'title' => 'Anreise', 'slug' => '', 'description' => '', 'published' => false])->assertRedirect();
    $category = FaqCategory::withoutBrandScope()->sole();
    expect($category->slug)->toBe('anreise');

    $this->actingAs($admin)->post("{$base}/categories/{$category->id}/entries", [
        'question' => 'Wo parke ich?', 'slug' => '', 'answer' => 'Hinten.', 'visibility' => 'members', 'published' => false,
    ])->assertRedirect();
    $entry = FaqEntry::withoutBrandScope()->sole();
    expect($entry->slug)->toBe('wo-parke-ich')->and($entry->visibility->value)->toBe('members');

    $this->actingAs($admin)->post("{$base}/entries/{$entry->id}/publish")->assertRedirect();
    expect($entry->fresh()->published_at)->not->toBeNull();
    $this->actingAs($admin)->delete("{$base}/entries/{$entry->id}/publish")->assertRedirect();
    expect($entry->fresh()->published_at)->toBeNull();

    $this->actingAs($admin)->put("{$base}/entries/{$entry->id}", [
        'question' => 'Wo parke ich bitte?', 'slug' => 'wo-parke-ich', 'answer' => 'Vorne.', 'visibility' => 'public', 'published' => true, 'categoryId' => $category->id,
    ])->assertRedirect();
    expect($entry->fresh()->answer)->toBe('Vorne.');

    // A category with questions is not deleted without the confirmation flag.
    $this->actingAs($admin)->delete("{$base}/categories/{$category->id}")->assertSessionHasErrors('category');
    $this->actingAs($admin)->delete("{$base}/categories/{$category->id}", ['with_entries' => true])->assertRedirect("{$base}");
    expect(FaqCategory::withoutBrandScope()->count())->toBe(0)->and(FaqEntry::withoutBrandScope()->count())->toBe(0);
});

it('refuses a slug that another category or question of the brand already uses, over HTTP too', function (): void {
    $this->activateModule('faq', $this->brand);
    $category = faqCategory(['slug' => 'faq']);
    [$operator, $admin] = faqConsoleOperator($this->brand);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/faq/categories/{$category->id}/entries", [
        'question' => 'Eine Frage', 'slug' => 'faq', 'answer' => 'x', 'visibility' => 'public', 'published' => false,
    ])->assertSessionHasErrors('slug');
});

it('saves a reordered list and refuses a list that does not match', function (): void {
    $this->activateModule('faq', $this->brand);
    $a = faqCategory(['slug' => 'a', 'position' => 0]);
    $b = faqCategory(['slug' => 'b', 'position' => 1]);
    [$operator, $admin] = faqConsoleOperator($this->brand);
    $url = "http://{$operator->admin_host}/admin/faq/order";

    $this->actingAs($admin)->put($url, ['brand_id' => $this->brand->getKey(), 'ids' => [$b->id, $a->id]])->assertRedirect();
    expect(FaqCategory::withoutBrandScope()->orderBy('position')->pluck('slug')->all())->toBe(['b', 'a']);

    $this->actingAs($admin)->put($url, ['brand_id' => $this->brand->getKey(), 'ids' => [$a->id]])->assertSessionHasErrors('ids');
});

it('saves a reordered list of questions', function (): void {
    $this->activateModule('faq', $this->brand);
    $category = faqCategory(['slug' => 'c']);
    $one = faqEntry($category, ['slug' => 'one', 'position' => 0]);
    $two = faqEntry($category, ['slug' => 'two', 'position' => 1]);
    [$operator, $admin] = faqConsoleOperator($this->brand);

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/faq/categories/{$category->id}/entries/order", ['ids' => [$two->id, $one->id]])->assertRedirect();

    expect(FaqEntry::withoutBrandScope()->orderBy('position')->pluck('slug')->all())->toBe(['two', 'one']);
});

it('answers 404 for a category of a brand outside the console scope, not 403', function (): void {
    $this->activateModule('faq', $this->brand);
    $other = Brand::factory()->create();
    $this->activateModule('faq', $other);
    $foreign = app(BrandContext::class)->withBrand($other, fn () => faqCategory(['slug' => 'fremd']));
    [$operator] = faqConsoleOperator($this->brand);

    $scoped = brandConsoleUser($this->brand, ['platform.access-admin', 'faq.manage-entries']);
    $this->actingAs($scoped)->get("http://{$operator->admin_host}/admin/faq/categories/{$foreign->id}/edit")->assertNotFound();
});

it('renders the edit pages with the entries of the category', function (): void {
    $this->activateModule('faq', $this->brand);
    $category = faqCategory(['slug' => 'c']);
    $entry = faqEntry($category, ['slug' => 'one']);
    [$operator, $admin] = faqConsoleOperator($this->brand);
    $base = "http://{$operator->admin_host}/admin/faq";

    $this->actingAs($admin)->get("{$base}/categories/{$category->id}/edit")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/faq/CategoryEdit')->where('entries.0.slug', 'one'));
    $this->actingAs($admin)->get("{$base}/entries/{$entry->id}/edit")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/faq/EntryEdit')->where('entry.slug', 'one')->where('canUploadImages', false));
});

it('renders the preview through the same Markdown pipeline and refuses it without the capability', function (): void {
    $this->activateModule('faq', $this->brand);
    [$operator, $admin] = faqConsoleOperator($this->brand);
    $stranger = brandConsoleUser($this->brand, ['platform.access-admin']);
    $url = "http://{$operator->admin_host}/admin/faq/preview";

    $this->actingAs($admin)->postJson($url, ['brand_id' => $this->brand->getKey(), 'answer' => "<script>x</script>\n\n**ok**"])
        ->assertOk()->assertJsonPath('html', fn (string $html) => str_contains($html, '<strong>ok</strong>') && ! str_contains($html, '<script'));
    $this->actingAs($stranger)->postJson($url, ['brand_id' => $this->brand->getKey(), 'answer' => 'x'])->assertForbidden();
});

it('writes an audit row for a console write', function (): void {
    $this->activateModule('faq', $this->brand);
    [$operator, $admin] = faqConsoleOperator($this->brand);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/faq/categories", ['brand_id' => $this->brand->getKey(), 'title' => 'Audit', 'slug' => '', 'description' => '', 'published' => true]);

    expect(DB::table('audit_log_entries')->where('action', 'faq.category.created')->where('brand_id', $this->brand->getKey())->exists())->toBeTrue();
});

it('confirms publishing and unpublishing with a toast', function (): void {
    $this->activateModule('faq', $this->brand);
    [$operator, $admin] = faqConsoleOperator($this->brand);
    $base = "http://{$operator->admin_host}/admin/faq";
    $category = faqCategory(['title' => 'Anreise', 'slug' => 'anreise']);
    $entry = faqEntry($category, ['slug' => 'parken']);

    $this->actingAs($admin)->post("{$base}/entries/{$entry->id}/publish")
        ->assertSessionHas('inertia.flash_data.toast.type', 'success')
        ->assertSessionHas('inertia.flash_data.toast.message', __('Question published.'));
    $this->actingAs($admin)->delete("{$base}/entries/{$entry->id}/publish")
        ->assertSessionHas('inertia.flash_data.toast.message', __('Question unpublished.'));
    $this->actingAs($admin)->post("{$base}/categories/{$category->id}/publish")
        ->assertSessionHas('inertia.flash_data.toast.message', __('Category published.'));
    $this->actingAs($admin)->delete("{$base}/categories/{$category->id}/publish")
        ->assertSessionHas('inertia.flash_data.toast.message', __('Category unpublished.'));
});

it('offers image upload to a person who may manage media', function (): void {
    $this->activateModule('faq', $this->brand);
    $entry = faqEntry(faqCategory(['slug' => 'c']), ['slug' => 'one']);
    [$operator, $admin] = faqConsoleOperator($this->brand, [
        'platform.access-admin', 'platform.manage-media',
        ...array_map(static fn (Permission $case): string => $case->value, Permission::cases()),
    ]);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/faq/entries/{$entry->id}/edit")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canUploadImages', true));
});
