<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The FAQ writes of the token API (#750): update, delete, publish, unpublish and
 * ordering over the console's own Actions. Helper names are prefixed `faqWriteApi`.
 */

/** @return array<string, string> headers of a token holding $permissions, for brand `sxlan` with FAQ on */
function faqWriteApiHeaders(array $permissions = ['faq.manage-entries']): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::query()->where('slug', 'sxlan')->first() ?? Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Artisan::call('permissions:sync');
    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('faq'));

    return apiHeaders($secret);
}

/** A category and `$questions` entries in it, through the upsert the importer uses; returns their ids. */
function faqWriteApiSeed(mixed $test, array $headers, string $brand = 'sxlan', string $key = 'a', int $questions = 2): array
{
    $category = $test->postJson(apiUrl("brands/{$brand}/faq/categories"), ['reference' => "c:{$key}", 'title' => "Cat {$key}", 'slug' => "cat-{$key}", 'published' => false], $headers)->assertCreated()->json('data.id');
    $entries = [];

    for ($i = 1; $i <= $questions; $i++) {
        $entries[] = $test->postJson(apiUrl("brands/{$brand}/faq/entries"), [
            'reference' => "e:{$key}{$i}", 'categoryReference' => "c:{$key}", 'question' => "Question {$key}{$i}?", 'slug' => "q-{$key}{$i}",
            'answer' => 'Yes.', 'visibility' => 'public', 'published' => false, 'images' => [],
        ], $headers)->assertCreated()->json('data.id');
    }

    return [$category, $entries];
}

function faqWriteApiAudited(string $action): object
{
    return DB::table('audit_log_entries')->where('action', $action)->orderByDesc('id')->firstOrFail();
}

it('changes a category and a question as the console form does and names the token', function (): void {
    $headers = faqWriteApiHeaders();
    [$category, [$entry]] = faqWriteApiSeed($this, $headers);

    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}"), ['title' => 'Help', 'description' => 'All of it', 'published' => false], $headers)
        ->assertOk()->assertJsonPath('data.title', 'Help')->assertJsonPath('data.slug', 'cat-a')->assertJsonPath('data.description', 'All of it');
    $this->putJson(apiUrl("brands/sxlan/faq/entries/{$entry}"), ['question' => 'How?', 'answer' => 'Like so.', 'visibility' => 'members', 'published' => false], $headers)
        ->assertOk()->assertJsonPath('data.question', 'How?')->assertJsonPath('data.visibility', 'members')->assertJsonPath('data.categoryId', $category);

    foreach (['faq.category.updated', 'faq.entry.updated'] as $action) {
        expect(faqWriteApiAudited($action)->actor_type)->toBe('api_token');
    }

    $this->putJson(apiUrl("brands/sxlan/faq/entries/{$entry}"), ['question' => '', 'answer' => 'x'], $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('publishes and unpublishes, keeping the first publication date', function (): void {
    $headers = faqWriteApiHeaders();
    [$category, [$entry]] = faqWriteApiSeed($this, $headers);

    $this->postJson(apiUrl("brands/sxlan/faq/categories/{$category}:publish"), [], $headers)->assertOk()->assertJsonPath('data.published', true);
    $this->postJson(apiUrl("brands/sxlan/faq/entries/{$entry}:publish"), [], $headers)->assertOk()->assertJsonPath('data.published', true);
    expect(faqWriteApiAudited('faq.entry.published')->actor_type)->toBe('api_token')
        ->and(faqWriteApiAudited('faq.category.published')->actor_type)->toBe('api_token');

    $this->postJson(apiUrl("brands/sxlan/faq/entries/{$entry}:unpublish"), [], $headers)->assertOk()->assertJsonPath('data.published', false);
    $this->postJson(apiUrl("brands/sxlan/faq/categories/{$category}:unpublish"), [], $headers)->assertOk()->assertJsonPath('data.published', false);
    expect(faqWriteApiAudited('faq.entry.unpublished')->actor_type)->toBe('api_token');
});

it('orders the categories and the questions of a category', function (): void {
    $headers = faqWriteApiHeaders();
    [$a, [$a1, $a2]] = faqWriteApiSeed($this, $headers, key: 'a');
    [$b] = faqWriteApiSeed($this, $headers, key: 'b', questions: 0);

    $this->putJson(apiUrl('brands/sxlan/faq/categories/order'), ['ids' => [$b, $a]], $headers)->assertNoContent();
    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$a}/entries/order"), ['ids' => [$a2, $a1]], $headers)->assertNoContent();

    expect(FaqCategory::withoutBrandScope()->orderBy('position')->pluck('id')->all())->toBe([$b, $a])
        ->and(FaqEntry::withoutBrandScope()->orderBy('position')->pluck('id')->all())->toBe([$a2, $a1])
        ->and(faqWriteApiAudited('faq.category.reordered')->actor_type)->toBe('api_token');

    // Not exactly the current rows: refused as in the console, nothing moves.
    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$a}/entries/order"), ['ids' => [$a1]], $headers)->assertStatus(422);
    $this->putJson(apiUrl('brands/sxlan/faq/categories/order'), ['ids' => ['nope']], $headers)->assertStatus(422);
    expect(FaqEntry::withoutBrandScope()->orderBy('position')->pluck('id')->all())->toBe([$a2, $a1]);
});

it('deletes a question, and a category only with its questions when told so', function (): void {
    $headers = faqWriteApiHeaders();
    [$category, [$one, $two]] = faqWriteApiSeed($this, $headers);

    $this->deleteJson(apiUrl("brands/sxlan/faq/entries/{$one}"), [], $headers)->assertNoContent();
    $this->deleteJson(apiUrl("brands/sxlan/faq/categories/{$category}"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('category');
    expect(FaqCategory::withoutBrandScope()->count())->toBe(1)->and(FaqEntry::withoutBrandScope()->count())->toBe(1);

    $this->deleteJson(apiUrl("brands/sxlan/faq/categories/{$category}?withEntries=true"), [], $headers)->assertNoContent();
    expect(FaqCategory::withoutBrandScope()->count())->toBe(0)->and(FaqEntry::withoutBrandScope()->count())->toBe(0)
        ->and(faqWriteApiAudited('faq.entry.deleted')->actor_type)->toBe('api_token')
        ->and(faqWriteApiAudited('faq.category.deleted')->actor_type)->toBe('api_token');
});

it('refuses every write without faq.manage-entries', function (): void {
    $full = faqWriteApiHeaders();
    [$category, [$entry]] = faqWriteApiSeed($this, $full);
    $none = faqWriteApiHeaders(['platform.view-brands']);
    $body = ['title' => 'x', 'question' => 'x', 'answer' => 'x'];

    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}"), $body, $none)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/faq/entries/{$entry}"), $body, $none)->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/faq/categories/{$category}"), [], $none)->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/faq/entries/{$entry}"), [], $none)->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/faq/categories/{$category}:publish"), [], $none)->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/faq/entries/{$entry}:unpublish"), [], $none)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/faq/categories/order'), ['ids' => []], $none)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}/entries/order"), ['ids' => []], $none)->assertForbidden();

    expect(FaqEntry::withoutBrandScope()->count())->toBe(2);
});

it('finds nothing of another brand', function (): void {
    $headers = faqWriteApiHeaders();
    $operatorId = Brand::query()->where('slug', 'sxlan')->sole()->operator_id;
    $other = Brand::factory()->create(['operator_id' => $operatorId, 'slug' => 'other']);
    Feature::for($other)->activate(app(ModuleGate::class)->featureName('faq'));
    [$category, [$entry]] = faqWriteApiSeed($this, $headers, brand: 'other', key: 'o');

    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}"), ['title' => 'Mine now'], $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/faq/entries/{$entry}"), ['question' => 'Mine', 'answer' => 'now'], $headers)->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/faq/entries/{$entry}"), [], $headers)->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/faq/categories/{$category}?withEntries=true"), [], $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/faq/categories/{$category}:publish"), [], $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}/entries/order"), ['ids' => [$entry]], $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/sxlan/faq/entries/'.Str::ulid()), ['question' => 'x', 'answer' => 'x'], $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/sxlan/faq/entries/not-an-id'), ['question' => 'x', 'answer' => 'x'], $headers)->assertNotFound();

    expect(FaqCategory::withoutBrandScope()->whereKey($category)->sole()->title)->toBe('Cat o')
        ->and(FaqEntry::withoutBrandScope()->count())->toBe(2);
});

it('refuses a brand that has FAQ switched off', function (): void {
    $headers = faqWriteApiHeaders();
    [$category] = faqWriteApiSeed($this, $headers);
    Feature::for(Brand::query()->where('slug', 'sxlan')->sole())->deactivate(app(ModuleGate::class)->featureName('faq'));

    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}"), ['title' => 'x'], $headers)->assertForbidden();
});

it('dry-runs the FAQ writes and leaves rows and audit alone', function (): void {
    $headers = faqWriteApiHeaders();
    [$category, [$one, $two]] = faqWriteApiSeed($this, $headers);
    $audit = DB::table('audit_log_entries')->count();
    $positions = FaqEntry::withoutBrandScope()->pluck('position', 'id')->all();

    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}?dryRun=true"), ['title' => 'Ghost'], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.title', 'Ghost');
    $this->postJson(apiUrl("brands/sxlan/faq/entries/{$one}:publish?dryRun=true"), [], $headers)->assertOk()->assertJsonPath('data.published', true);
    $this->putJson(apiUrl("brands/sxlan/faq/categories/{$category}/entries/order?dryRun=true"), ['ids' => [$two, $one]], $headers)->assertNoContent();
    $this->deleteJson(apiUrl("brands/sxlan/faq/categories/{$category}?withEntries=true&dryRun=true"), [], $headers)->assertNoContent();

    expect(FaqCategory::withoutBrandScope()->sole()->title)->toBe('Cat a')
        ->and(FaqEntry::withoutBrandScope()->count())->toBe(2)
        ->and(FaqEntry::withoutBrandScope()->pluck('position', 'id')->all())->toBe($positions)
        ->and(FaqEntry::withoutBrandScope()->whereKey($one)->sole()->isPublished())->toBeFalse()
        ->and(DB::table('audit_log_entries')->count())->toBe($audit);
});
