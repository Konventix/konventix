<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Actions\CreateFaqEntry;
use Konventix\Faq\Actions\DeleteFaqCategory;
use Konventix\Faq\Actions\DeleteFaqEntry;
use Konventix\Faq\Actions\UpdateFaqEntry;
use Konventix\Faq\Support\FaqMarkdown;
use Konventix\Platform\Actions\DeleteMediaItem;
use Konventix\Platform\Actions\StoreMediaUpload;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('faq', $this->brand);
});

function faqImage(Brand $brand): string
{
    return (string) app(StoreMediaUpload::class)->handle(
        brandId: (string) $brand->getKey(),
        file: UploadedFile::fake()->image('plan.png', 400, 200),
        altText: null,
        uploadedByUserId: null,
    )->getKey();
}

it('strips raw HTML and unsafe links but keeps tables, lists and emphasis', function (): void {
    $html = app(FaqMarkdown::class)->toHtml(
        "<script>alert(1)</script>\n\n**fett** <b onclick=\"x()\">roh</b>\n\n[böse](javascript:alert(1)) [gut](https://example.test)\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n- eins\n- zwei",
        $this->brand->getKey(),
    );

    expect($html)->not->toContain('<script')->not->toContain('onclick')->not->toContain('javascript:')
        ->and($html)->toContain('<strong>fett</strong>')->toContain('href="https://example.test"')
        ->toContain('<table>')->toContain('<li>eins</li>');
});

it('rewrites media:<ulid> to the current root-relative URL of a library image of the brand', function (): void {
    $id = faqImage($this->brand);

    $html = app(FaqMarkdown::class)->toHtml("![Lageplan](media:{$id})", $this->brand->getKey());

    expect($html)->toContain('<img')->toContain('alt="Lageplan"')->toContain('src="/storage/')->not->toContain('media:');
});

it('renders the alt text for unknown, foreign, deleted and protected media — never a 500', function (): void {
    $other = Brand::factory()->create();
    $foreign = faqImage($other);
    $deleted = faqImage($this->brand);
    DB::table('media_items')->where('id', $deleted)->delete();
    $unknown = strtolower((string) Str::ulid());

    foreach ([$foreign, $deleted, $unknown, 'not-a-ulid'] as $id) {
        $html = app(FaqMarkdown::class)->toHtml("![Lageplan](media:{$id})", $this->brand->getKey());

        expect($html)->toContain('Lageplan')->not->toContain('<img')->not->toContain('media:');
    }
});

it('lists the unique media ids and rewrites image placeholders', function (): void {
    $id = strtolower((string) Str::ulid());

    expect(app(FaqMarkdown::class)->mediaIds("![a](media:{$id}) ![b](media:{$id}) ![c](https://x.test/a.png)"))->toBe([$id])
        ->and(FaqMarkdown::replaceImagePlaceholders('![a](image:plan.png) ![b](image:other.png)', ['plan.png' => $id]))
        ->toBe("![a](media:{$id}) ![b](image:other.png)");
});

it('records a usage per referenced image, moves it with edits and refuses deleting a referenced image', function (): void {
    $keep = faqImage($this->brand);
    $drop = faqImage($this->brand);
    $category = faqCategory();

    $entry = faqSystem()->dispatch(CreateFaqEntry::class, $category, faqEntryInput(['answer' => "![a](media:{$keep}) ![b](media:{$drop})"]));
    $usages = fn (string $mediaId): int => DB::table('media_usages')->where('media_item_id', $mediaId)->where('module', 'faq')->where('entity_type', 'entry')->where('entity_id', $entry->getKey())->count();

    expect($usages($keep))->toBe(1)->and($usages($drop))->toBe(1);

    faqSystem()->dispatch(UpdateFaqEntry::class, $entry, faqEntryInput(['slug' => $entry->slug, 'answer' => "![a](media:{$keep})"]));
    expect($usages($keep))->toBe(1)->and($usages($drop))->toBe(0);

    expect(fn () => app(DeleteMediaItem::class)->handle(MediaItem::withoutBrandScope()->findOrFail($keep)))
        ->toThrow(ValidationException::class);

    faqSystem()->dispatch(DeleteFaqEntry::class, $entry);
    expect($usages($keep))->toBe(0);
});

it('releases the usages of every question when a category is deleted with its questions', function (): void {
    $id = faqImage($this->brand);
    $category = faqCategory();
    faqSystem()->dispatch(CreateFaqEntry::class, $category, faqEntryInput(['answer' => "![a](media:{$id})"]));

    faqSystem()->dispatch(DeleteFaqCategory::class, $category, true);

    expect(DB::table('media_usages')->where('media_item_id', $id)->count())->toBe(0);
});

it('does not record usages for media of another brand', function (): void {
    $foreign = faqImage(Brand::factory()->create());
    $entry = faqSystem()->dispatch(CreateFaqEntry::class, faqCategory(), faqEntryInput(['answer' => "![x](media:{$foreign})"]));

    expect(DB::table('media_usages')->where('media_item_id', $foreign)->count())->toBe(0)
        ->and($entry->answer)->toContain($foreign);
});

it('keeps inline code and soft breaks in the alt text of an unusable image', function (): void {
    $unknown = strtolower((string) Str::ulid());
    $html = app(FaqMarkdown::class)->toHtml("![use `npm ci` now](media:{$unknown})", $this->brand->getKey());

    expect($html)->toContain('use npm ci now')->not->toContain('<img')->not->toContain('<code>');
});

it('keeps https images and renders data, http and relative images as their escaped alt text', function (): void {
    $markdown = app(FaqMarkdown::class);
    $brand = $this->brand->getKey();

    expect($markdown->toHtml('![ok](https://example.org/a.png)', $brand))->toContain('<img src="https://example.org/a.png"');

    foreach (['data:image/png;base64,iVBORw0KGgo=', 'http://example.org/a.png', '/a.png', 'a.png', '//example.org/a.png'] as $url) {
        $html = $markdown->toHtml("![Plan <b>x</b>]({$url})", $brand);

        expect($html)->toContain('Plan')->not->toContain('<img')->not->toContain('<b>')->not->toContain($url);
    }
});

it('resolves an upper-case media ULID like the lower-case one', function (): void {
    $id = faqImage($this->brand);
    $html = app(FaqMarkdown::class)->toHtml('![Plan](MEDIA:'.strtoupper($id).')', $this->brand->getKey());

    expect($html)->toContain('<img')->toContain('src="/storage/');
});

it('renders the alt text for a library medium that is no image', function (): void {
    $id = (string) app(StoreMediaUpload::class)->handle(
        brandId: (string) $this->brand->getKey(),
        file: UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
        altText: null,
        uploadedByUserId: null,
    )->getKey();

    $html = app(FaqMarkdown::class)->toHtml("![Notizen](media:{$id})", $this->brand->getKey());

    expect($html)->toContain('Notizen')->not->toContain('<img');
});
