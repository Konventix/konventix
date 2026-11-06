<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;

/**
 * Uploading to a brand's media library through the token API (#736, D-V1-03
 * amended): the console's own Action and rule set (`MediaUploadRules`) behind
 * `POST brands/{brand}/media`. Helper names are prefixed `platformMediaUpload`.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/** @return array{secret: string, brand: Brand, headers: array<string, string>} */
function platformMediaUploadWorld(array $permissions = ['platform.manage-media']): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);

    return ['secret' => $secret, 'brand' => $brand, 'headers' => apiHeaders($secret)];
}

it('stores a picture in the brand\'s library and answers with the id to choose it by', function (): void {
    ['brand' => $brand, 'headers' => $headers] = platformMediaUploadWorld(['platform.manage-media', 'platform.view-media']);

    $response = $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('logo.png', 400, 200), 'altText' => 'The logo'], $headers)
        ->assertCreated()
        ->assertJsonPath('data.name', 'logo.png')
        ->assertJsonPath('data.mimeType', 'image/png')
        ->assertJsonPath('data.altText', 'The logo')
        ->assertJsonPath('data.width', 400)
        ->assertJsonPath('data.landscape', true);

    $item = MediaItem::withoutBrandScope()->sole();
    expect($response->json('data.id'))->toBe($item->getKey())
        ->and($item->brand_id)->toBe($brand->getKey())
        ->and($item->uploaded_by_user_id)->toBeNull();
    Storage::disk('media')->assertExists($item->path);

    // The doorway keeps storage detail inside Platform, like the list.
    expect($response->getContent())->not->toContain($item->path);

    // The same item is what the list offers.
    $this->getJson(apiUrl('brands/sxlan/media'), $headers)->assertOk()->assertJsonPath('data.0.id', $item->getKey());
    expectMatchesOpenApi($response, 'post', '/brands/{brand}/media');
});

it('accepts a PDF', function (): void {
    ['headers' => $headers] = platformMediaUploadWorld();

    $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->create('rules.pdf', 100, 'application/pdf')], $headers)
        ->assertCreated()->assertJsonPath('data.mimeType', 'application/pdf')->assertJsonPath('data.width', null);
});

it('audits the upload and names the token', function (): void {
    ['headers' => $headers] = platformMediaUploadWorld();

    $id = $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('logo.png', 400, 200)], $headers)->assertCreated()->json('data.id');

    $entry = DB::table('audit_log_entries')->where('action', 'platform.media.uploaded')->sole();
    expect($entry->subject_id)->toBe($id)
        ->and($entry->actor_type)->toBe('api_token')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->context)->not->toContain('logo.png');
});

it('refuses a file over 10 MB, a type the library does not take, and an SVG, also one renamed to .png', function (): void {
    ['headers' => $headers] = platformMediaUploadWorld();
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    foreach ([
        UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'),
        UploadedFile::fake()->createWithContent('notes.txt', 'hello'),
        UploadedFile::fake()->createWithContent('logo.svg', $svg),
        UploadedFile::fake()->createWithContent('logo.png', $svg),
        UploadedFile::fake()->createWithContent('broken.png', 'not a picture'),
    ] as $file) {
        $this->post(apiUrl('brands/sxlan/media'), ['file' => $file], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('file');
    }

    $this->post(apiUrl('brands/sxlan/media'), [], $headers)->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('a.png'), 'altText' => str_repeat('x', 256)], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('altText');

    expect(MediaItem::withoutBrandScope()->count())->toBe(0);
});

it('refuses a token without the capability, and a view-only token, and writes nothing', function (): void {
    ['headers' => $headers] = platformMediaUploadWorld(['platform.view-media']);

    $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('logo.png')], $headers)
        ->assertForbidden()->assertJsonPath('code', 'forbidden');

    expect(MediaItem::withoutBrandScope()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'platform.media.uploaded')->exists())->toBeFalse();
});

it('does not reach a brand outside the token\'s operator', function (): void {
    ['headers' => $headers] = platformMediaUploadWorld();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'foreign']);
    app(BrandContext::class)->set($foreign);

    $this->post(apiUrl('brands/foreign/media'), ['file' => UploadedFile::fake()->image('logo.png')], $headers)
        ->assertNotFound();

    expect(MediaItem::withoutBrandScope()->count())->toBe(0);
});

it('refuses a dry run instead of writing the file', function (): void {
    ['headers' => $headers] = platformMediaUploadWorld();

    $this->post(apiUrl('brands/sxlan/media?dryRun=true'), ['file' => UploadedFile::fake()->image('logo.png')], $headers)
        ->assertStatus(400)->assertJsonPath('code', 'dry_run_unsupported');

    expect(MediaItem::withoutBrandScope()->count())->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('makes one item of a retried upload with the same Idempotency-Key, and refuses the key for another file', function (): void {
    ['headers' => $headers] = platformMediaUploadWorld();
    $headers['Idempotency-Key'] = 'logo-1';
    $file = fn (int $width) => UploadedFile::fake()->image('logo.png', $width, 100);

    $first = $this->post(apiUrl('brands/sxlan/media'), ['file' => $file(300)], $headers)->assertCreated()->json('data.id');
    $this->post(apiUrl('brands/sxlan/media'), ['file' => $file(300)], $headers)
        ->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first);
    $this->post(apiUrl('brands/sxlan/media'), ['file' => $file(500)], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');

    expect(MediaItem::withoutBrandScope()->count())->toBe(1);
});

it('has an upload limiter of its own, below the general one', function (): void {
    config(['extensibility.api.upload_per_minute' => 2]);
    ['headers' => $headers] = platformMediaUploadWorld(['platform.manage-media', 'platform.view-media']);

    foreach (range(1, 2) as $i) {
        $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image("l{$i}.png")], $headers)->assertCreated();
    }

    $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('l3.png')], $headers)
        ->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    // Other calls are not held back by it.
    $this->getJson(apiUrl('brands/sxlan/media'), $headers)->assertOk();
});
