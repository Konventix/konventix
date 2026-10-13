<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Models\MediaItem;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brandId = (string) $this->withBrand()->getKey();
});

function mediaMemoItem(string $brandId, array $attributes = []): MediaItem
{
    $item = MediaItem::factory()->make($attributes);
    $item->brand_id = $brandId;
    $item->save();

    return $item;
}

function mediaMemoReads(array $queries): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"media_items"')));
}

it('reads a media item once per request however often it is referenced', function (): void {
    $item = mediaMemoItem($this->brandId);
    $id = (string) $item->getKey();

    $queries = queryBudgetQueries(function () use ($id): void {
        $media = app(MediaLibrary::class);
        $media->referenceFor($id);
        $media->referenceFor($id, 'thumb');
        $media->urlFor($id);
        app(MediaLibrary::class)->urlFor($id, 'thumb');
    });

    expect(mediaMemoReads($queries))->toBe(1);
});

it('reads many items in one query and serves the later single reads from memory', function (): void {
    $a = mediaMemoItem($this->brandId, ['alt_text' => 'A']);
    $b = mediaMemoItem($this->brandId, ['alt_text' => 'B']);
    $ids = [(string) $a->getKey(), (string) $b->getKey(), 'missing-id'];

    $queries = queryBudgetQueries(function () use ($ids): void {
        $media = app(MediaLibrary::class);
        $references = $media->referencesFor($ids);

        expect($references['missing-id'])->toBeNull()
            ->and($references[$ids[0]]['altText'] ?? null)->toBe('A')
            ->and($media->referenceFor($ids[1])['altText'] ?? null)->toBe('B')
            ->and($media->referenceFor('missing-id'))->toBeNull()
            ->and($media->urlsFor($ids))->toHaveKeys($ids);
    });

    expect(mediaMemoReads($queries))->toBe(1);
});

it('sees an item changed, deleted or created later in the same request', function (): void {
    $item = mediaMemoItem($this->brandId, ['alt_text' => 'Before']);
    $id = (string) $item->getKey();
    $media = app(MediaLibrary::class);

    expect($media->referenceFor($id)['altText'])->toBe('Before')
        ->and($media->referenceFor('01JNEWNEWNEWNEWNEWNEWNEW00'))->toBeNull();

    $item->update(['alt_text' => 'After']);
    expect($media->referenceFor($id)['altText'])->toBe('After');

    $item->delete();
    expect($media->referenceFor($id))->toBeNull();

    $late = MediaItem::factory()->make();
    $late->brand_id = $this->brandId;
    $late->id = '01JNEWNEWNEWNEWNEWNEWNEW00';
    $late->save();
    expect($media->referenceFor('01JNEWNEWNEWNEWNEWNEWNEW00'))->not->toBeNull();
});

it('starts empty on the next request', function (): void {
    $id = (string) mediaMemoItem($this->brandId)->getKey();
    app(MediaLibrary::class)->referenceFor($id);
    app()->forgetScopedInstances();

    $queries = queryBudgetQueries(fn () => app(MediaLibrary::class)->referenceFor($id));

    expect(mediaMemoReads($queries))->toBe(1);
});

it('drops the memo when access is changed in bulk', function (): void {
    $id = (string) mediaMemoItem($this->brandId, ['variants' => ['thumb' => 'x/thumb.webp']])->getKey();
    $media = app(MediaLibrary::class);
    $protected = app(ProtectedMedia::class);

    expect($media->urlFor($id, 'thumb'))->not->toBeNull();

    $protected->restrict([$id]);
    expect($media->referenceFor($id, 'thumb'))->toBeNull()
        ->and($media->urlFor($id, 'thumb'))->toBeNull();

    $protected->release([$id]);
    expect($media->urlFor($id, 'thumb'))->not->toBeNull();
});

it('hands a cached web payload a root-relative media URL and a mail the absolute one', function (): void {
    config(['filesystems.disks.media.public_direct' => false]);
    $id = (string) mediaMemoItem($this->brandId)->getKey();
    $media = app(MediaLibrary::class);

    $relative = $media->urlFor($id, absolute: false);
    $absolute = $media->urlFor($id);

    expect($relative)->toStartWith('/')
        ->and($absolute)->toStartWith('http')
        ->and($absolute)->toEndWith($relative)
        ->and($media->urlsFor([$id], absolute: false)[$id])->toBe($relative)
        ->and($media->referenceFor($id, absolute: false)['url'])->toBe($relative)
        ->and($media->referencesFor([$id], absolute: false)[$id]['url'])->toBe($relative);
});
