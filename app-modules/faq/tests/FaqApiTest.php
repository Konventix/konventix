<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Data\FaqImageData;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Support\FaqImageUploads;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Storage\DiskResolver;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    Storage::fake('media');
});

/** @return array{0: Brand, 1: string} */
function faqApiFixture(array $permissions = ['faq.manage-entries'], bool $moduleOn = true): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Artisan::call('permissions:sync');

    if ($moduleOn) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('faq'));
    }

    return [$brand, $secret];
}

/** A real 1x1 PNG. */
function faqPng(): string
{
    return base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
}

function faqCategoryBody(array $overrides = []): array
{
    return ['reference' => 'eventula:help-category:1', 'title' => 'FAQ', 'slug' => 'faq', 'description' => null, 'position' => 0, 'published' => true, ...$overrides];
}

function faqEntryBody(array $overrides = []): array
{
    return [
        'reference' => 'eventula:help-entry:14', 'categoryReference' => 'eventula:help-category:1',
        'question' => 'Wie komme ich hin?', 'slug' => 'anreise', 'answer' => "Siehe Plan:\n\n![Lageplan](image:plan.png)",
        'visibility' => 'public', 'position' => 0, 'published' => true,
        'images' => [['name' => 'plan.png', 'contentBase64' => faqPng(), 'alt' => 'Lageplan']], ...$overrides,
    ];
}

it('upserts a category by reference: 201 first, 200 after, one row', function (): void {
    [$brand, $secret] = faqApiFixture();
    $url = apiUrl('brands/sxlan/faq/categories');

    $this->postJson($url, faqCategoryBody(), apiHeaders($secret))->assertStatus(201)->assertJsonPath('data.slug', 'faq');
    $this->postJson($url, faqCategoryBody(['title' => 'Häufige Fragen']), apiHeaders($secret))->assertOk()->assertJsonPath('data.title', 'Häufige Fragen');

    expect(FaqCategory::withoutBrandScope()->count())->toBe(1);
});

it('stores an entry\'s images once, rewrites the placeholders and records the usage', function (): void {
    [$brand, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);

    $first = $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(), apiHeaders($secret))->assertStatus(201);
    $mediaId = $first->json('data.images')['plan.png'];
    $second = $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['question' => 'Wie komme ich hin? (neu)']), apiHeaders($secret))->assertOk();

    $entry = FaqEntry::withoutBrandScope()->sole();
    expect($second->json('data.images')['plan.png'])->toBe($mediaId)
        ->and($entry->answer)->toContain("![Lageplan](media:{$mediaId})")->not->toContain('image:')
        ->and($entry->question)->toContain('(neu)')
        ->and(DB::table('media_items')->count())->toBe(1)
        ->and(DB::table('media_usages')->where('module', 'faq')->where('entity_id', $entry->id)->count())->toBe(1);
});

it('refuses an explicit slug that clashes with another row, names it, and accepts the same reference again', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);

    // Old Eventula anchors must survive: a clash is refused, never suffixed.
    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['slug' => 'faq', 'images' => [], 'answer' => 'x']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['slug']);
    expect(FaqEntry::withoutBrandScope()->count())->toBe(0);

    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['images' => [], 'answer' => 'x']), apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['images' => [], 'answer' => 'y']), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.slug', 'anreise');

    // Another reference may not take the slug either.
    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['reference' => 'eventula:help-entry:15', 'images' => [], 'answer' => 'x']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['slug']);

    // A typed slug is validated, not normalised.
    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['reference' => 'eventula:help-entry:16', 'slug' => 'Not A Slug', 'images' => [], 'answer' => 'x']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['slug']);

    // No slug: generated from the question.
    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['reference' => 'eventula:help-entry:17', 'slug' => null, 'question' => 'Was kostet es?', 'images' => [], 'answer' => 'x']), apiHeaders($secret))
        ->assertStatus(201)->assertJsonPath('data.slug', 'was-kostet-es');
});

it('writes nothing in a dry run, files included, and still validates the payload', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories?dryRun=true'), faqCategoryBody(), apiHeaders($secret))
        ->assertStatus(201)->assertHeader('Konventix-Dry-Run', 'true');
    expect(FaqCategory::withoutBrandScope()->count())->toBe(0);

    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('brands/sxlan/faq/entries?dryRun=true'), faqEntryBody(), apiHeaders($secret))->assertStatus(201);

    expect(FaqEntry::withoutBrandScope()->count())->toBe(0)
        ->and(DB::table('media_items')->count())->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toBe([]);

    $this->postJson(apiUrl('brands/sxlan/faq/entries?dryRun=true'), faqEntryBody(['images' => [['name' => 'plan.png', 'contentBase64' => base64_encode('kein bild')]]]), apiHeaders($secret))
        ->assertStatus(422);
});

it('refuses bad images, unknown placeholders and unknown categories with 422', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);
    $post = fn (array $overrides) => $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody($overrides), apiHeaders($secret));

    $post(['images' => [['name' => 'plan.png', 'contentBase64' => '!!!nicht-base64!!!']]])->assertStatus(422);
    $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
    $post(['images' => [['name' => 'plan.svg', 'contentBase64' => $svg]], 'answer' => '![x](image:plan.svg)'])->assertStatus(422);
    $post(['answer' => '![x](image:fehlt.png)'])->assertStatus(422);
    $post(['categoryReference' => 'eventula:help-category:999'])->assertStatus(422);
    $post(['images' => [['name' => 'plan.png', 'contentBase64' => faqPng()], ['name' => 'plan.png', 'contentBase64' => faqPng()]]])->assertStatus(422);

    expect(FaqEntry::withoutBrandScope()->count())->toBe(0);
});

it('answers 422, not 500, when the entry reference and the image name together overflow the library reference', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);

    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody([
        'reference' => str_repeat('r', 120),
        'answer' => '![x](image:'.str_repeat('a', 76).'.png)',
        'images' => [['name' => str_repeat('a', 76).'.png', 'contentBase64' => faqPng()]],
    ]), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['images.0.name']);

    expect(DB::table('media_items')->count())->toBe(0);
});

it('refuses to reuse an image an earlier run stored that has been deleted since', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(), apiHeaders($secret))->assertStatus(201);

    DB::table('media_usages')->delete();
    DB::table('media_items')->delete();

    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['images.0.name']);
});

it('needs the capability, an active module and a brand of the token\'s operator', function (): void {
    [$brand, $secret] = faqApiFixture(moduleOn: false);
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertForbidden();

    $this->postJson(apiUrl('brands/other/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertNotFound();

    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('faq'));
    [, , $without] = apiTokenFor(['platform.import-data']);
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($without))->assertForbidden();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);
});

it('refuses the list endpoints while the module is off', function (): void {
    [$brand, $secret] = faqApiFixture(moduleOn: false);

    $this->getJson(apiUrl('brands/sxlan/faq/categories'), apiHeaders($secret))->assertForbidden();
    $this->getJson(apiUrl('brands/sxlan/faq/entries'), apiHeaders($secret))->assertForbidden();

    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('faq'));
    $this->getJson(apiUrl('brands/sxlan/faq/categories'), apiHeaders($secret))->assertOk();
});

it('lists categories and entries with the list envelope and their references', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret));
    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['images' => [], 'answer' => 'x']), apiHeaders($secret));

    $this->getJson(apiUrl('brands/sxlan/faq/categories'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.reference', 'eventula:help-category:1');
    $this->getJson(apiUrl('brands/sxlan/faq/entries?category=eventula:help-category:1'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.0.categoryReference', 'eventula:help-category:1')->assertJsonPath('data.0.slug', 'anreise');
});

it('leaves no file behind when the slug is refused, and a corrected retry stores each image once', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);

    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['slug' => 'faq']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['slug']);
    expect(Storage::disk('media')->allFiles())->toBe([])
        ->and(DB::table('media_items')->count())->toBe(0);

    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(), apiHeaders($secret))->assertStatus(201);
    expect(Storage::disk('media')->allFiles())->toHaveCount(1)
        ->and(DB::table('media_items')->count())->toBe(1);
});

it('refuses an image placeholder with a title, which the rewrite would not see', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);

    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['answer' => '![x](image:plan.png "Titel")']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['answer']);
    expect(DB::table('media_items')->count())->toBe(0);
});

it('refuses an oversized base64 payload before decoding it', function (): void {
    [, $secret] = faqApiFixture();
    $this->postJson(apiUrl('brands/sxlan/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertStatus(201);

    $this->postJson(apiUrl('brands/sxlan/faq/entries'), faqEntryBody(['images' => [['name' => 'plan.png', 'contentBase64' => str_repeat('A', 14_000_000)]]]), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['images.0.contentBase64']);
});

it('cannot write to a real brand of another operator', function (): void {
    [, $secret] = faqApiFixture();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'fremd']);
    Feature::for($foreign)->activate(app(ModuleGate::class)->featureName('faq'));

    $this->postJson(apiUrl('brands/fremd/faq/categories'), faqCategoryBody(), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl('brands/fremd/faq/entries'), apiHeaders($secret))->assertNotFound();

    expect(FaqCategory::withoutBrandScope()->count())->toBe(0);
});

it('refuses images over 40 MiB together at the image that crosses the limit', function (): void {
    $bytes = base64_encode(str_repeat("\0", 9 * 1024 * 1024));
    $images = array_map(fn (int $i): FaqImageData => new FaqImageData("img{$i}", $bytes, null), range(0, 4));

    $thrown = null;

    try {
        app(FaqImageUploads::class)->decode($images, 'ref');
    } catch (ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()->and(array_key_exists('images.4.contentBase64', $thrown->errors()))->toBeTrue();
});

it('removes stored files when a later step fails, and never throws from the cleanup', function (): void {
    Storage::fake('media');
    $brand = Brand::factory()->create();
    $uploads = app(FaqImageUploads::class);
    $decoded = $uploads->decode([new FaqImageData('a', faqPng(), null)], 'ref');
    $ids = $uploads->store((string) $brand->getKey(), 'ref', $decoded, false);

    expect($ids)->toHaveKey('a')->and(Storage::disk('media')->allFiles())->not->toBeEmpty();

    $uploads->discard();
    expect(Storage::disk('media')->allFiles())->toBe([]);

    $disks = Mockery::mock(DiskResolver::class);
    $disks->shouldReceive('filesystem')->once()->andThrow(new RuntimeException('disk gone'));
    $failing = app()->make(FaqImageUploads::class, ['disks' => $disks]);
    $failing->store((string) $brand->getKey(), 'ref2', $failing->decode([new FaqImageData('b', faqPng(), null)], 'ref2'), false);

    $failing->discard(); // reports, does not throw
    expect(Storage::disk('media')->allFiles())->not->toBeEmpty();
});
