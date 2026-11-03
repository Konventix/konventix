<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Actions\PruneUnattachedUploads;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Media\UploadReferences;
use Konventix\Platform\Media\VariantFit;
use Konventix\Platform\Media\VariantSpec;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;

beforeEach(fn () => Storage::fake('media'));

/**
 * Stores an upload and back-dates it.
 */
function prunableUpload(string $brandId, MediaAccess $access, int $ageDays, ?string $by = null): string
{
    $path = tempnam(sys_get_temp_dir(), 'kvx');
    file_put_contents($path, platformJpegWithExif(100, 100));

    $id = app(ProtectedMedia::class)->store($brandId, new UploadedFile($path, 'a.jpg', 'image/jpeg', null, true), $access, $by);
    MediaItem::withoutBrandScope()->whereKey($id)->update(['created_at' => now()->subDays($ageDays)]);

    return $id;
}

function prunableExists(string $id): bool
{
    return MediaItem::withoutBrandScope()->whereKey($id)->exists();
}

it('deletes an old unattached protected upload with its files and keeps everything else', function (): void {
    $brandId = (string) $this->withBrand()->getKey();

    $old = prunableUpload($brandId, MediaAccess::Protected, 8, (string) Str::ulid());
    app(ProtectedMedia::class)->renderVariants($old, [new VariantSpec('thumb', VariantFit::Square, 50)]);
    $oldItem = MediaItem::withoutBrandScope()->findOrFail($old);
    $files = [$oldItem->path, ...array_values($oldItem->variants)];

    $young = prunableUpload($brandId, MediaAccess::Protected, 6);
    $used = prunableUpload($brandId, MediaAccess::Protected, 30);
    app(MediaLibrary::class)->recordUsage($used, 'gallery', 'image', (string) Str::ulid());
    $public = prunableUpload($brandId, MediaAccess::Public, 30);
    $library = prunableUpload($brandId, MediaAccess::Library, 30);

    $result = app(PruneUnattachedUploads::class)->handle(7);

    expect($result)->toBe(['candidates' => 1, 'deleted' => 1, 'referenced' => 0, 'failed' => 0])
        ->and(prunableExists($old))->toBeFalse()
        ->and(count($files))->toBe(2);

    foreach ($files as $file) {
        expect(Storage::disk('media')->exists($file))->toBeFalse();
    }

    expect(MediaItem::withoutBrandScope()->whereKey([$young, $used, $public, $library])->count())->toBe(4)
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $used)->exists())->toBeTrue();
});

it('honours the grace boundary', function (): void {
    $brandId = (string) $this->withBrand()->getKey();
    $this->travelTo(now()->startOfSecond());

    $justInside = prunableUpload($brandId, MediaAccess::Protected, 7);
    MediaItem::withoutBrandScope()->whereKey($justInside)->update(['created_at' => now()->subDays(7)->addSecond()]);
    $justOutside = prunableUpload($brandId, MediaAccess::Protected, 7);
    MediaItem::withoutBrandScope()->whereKey($justOutside)->update(['created_at' => now()->subDays(7)->subSecond()]);

    app(PruneUnattachedUploads::class)->handle(7);

    expect(prunableExists($justInside))->toBeTrue()
        ->and(prunableExists($justOutside))->toBeFalse();
});

it('keeps an upload a tagged module reference carries, and one whose check throws', function (): void {
    $brandId = (string) $this->withBrand()->getKey();
    $carried = prunableUpload($brandId, MediaAccess::Protected, 30);
    $doubtful = prunableUpload($brandId, MediaAccess::Protected, 30);
    $loose = prunableUpload($brandId, MediaAccess::Protected, 30);
    $asked = new ArrayObject;

    $this->app->bind('test.references', fn () => new class($carried, $doubtful, $asked) implements UploadReferences
    {
        public function __construct(private readonly string $carried, private readonly string $doubtful, private readonly ArrayObject $asked) {}

        public function isReferenced(string $mediaId, string $brandId): bool
        {
            $this->asked[$mediaId] = $brandId;

            if ($mediaId === $this->doubtful) {
                throw new RuntimeException('table gone');
            }

            return $mediaId === $this->carried;
        }
    });
    $this->app->tag(['test.references'], UploadReferences::TAG);

    $result = app(PruneUnattachedUploads::class)->handle(7);

    expect($result)->toBe(['candidates' => 3, 'deleted' => 1, 'referenced' => 2, 'failed' => 0])
        ->and($asked[$loose])->toBe($brandId)
        ->and(prunableExists($carried))->toBeTrue()
        ->and(prunableExists($doubtful))->toBeTrue()
        ->and(prunableExists($loose))->toBeFalse();
});

it('counts in a dry run and deletes nothing', function (): void {
    $brandId = (string) $this->withBrand()->getKey();
    $old = prunableUpload($brandId, MediaAccess::Protected, 30);
    $path = MediaItem::withoutBrandScope()->findOrFail($old)->path;

    $this->artisan('media:prune-unattached', ['--dry-run' => true])->assertSuccessful();

    expect(prunableExists($old))->toBeTrue()
        ->and(Storage::disk('media')->exists($path))->toBeTrue()
        ->and(app(PruneUnattachedUploads::class)->handle(7, dryRun: true)['deleted'])->toBe(1);
});

it('is idempotent and logs the counts', function (): void {
    $brandId = (string) $this->withBrand()->getKey();
    prunableUpload($brandId, MediaAccess::Protected, 30);
    prunableUpload($brandId, MediaAccess::Protected, 30);
    Log::spy();

    $this->artisan('media:prune-unattached')->assertSuccessful();
    $this->artisan('media:prune-unattached')->assertSuccessful();

    Log::shouldHaveReceived('info')->with('Unattached uploads pruned.', Mockery::on(fn (array $context): bool => $context['deleted'] === 2 && $context['dry_run'] === false))->once();
    Log::shouldHaveReceived('info')->with('Unattached uploads pruned.', Mockery::on(fn (array $context): bool => $context['deleted'] === 0))->once();

    expect(MediaItem::withoutBrandScope()->count())->toBe(0);
});

it('walks a backlog larger than one chunk', function (): void {
    $brandId = (string) $this->withBrand()->getKey();
    $ids = [];

    for ($i = 0; $i < PruneUnattachedUploads::CHUNK + 5; $i++) {
        $ids[] = prunableUpload($brandId, MediaAccess::Protected, 30);
    }

    expect(app(PruneUnattachedUploads::class)->handle(7)['deleted'])->toBe(PruneUnattachedUploads::CHUNK + 5)
        ->and(MediaItem::withoutBrandScope()->whereKey($ids)->count())->toBe(0);
});

it('takes the grace period from --days and the config, and refuses a zero one', function (): void {
    $brandId = (string) $this->withBrand()->getKey();
    $twoDays = prunableUpload($brandId, MediaAccess::Protected, 2);

    $this->artisan('media:prune-unattached')->assertSuccessful();
    expect(prunableExists($twoDays))->toBeTrue();

    config(['platform.media.unattached_upload_days' => 1]);
    $this->artisan('media:prune-unattached', ['--days' => 5])->assertSuccessful();
    expect(prunableExists($twoDays))->toBeTrue();

    $this->artisan('media:prune-unattached')->assertSuccessful();
    expect(prunableExists($twoDays))->toBeFalse();

    $this->artisan('media:prune-unattached', ['--days' => 0])->assertFailed();
});

it('admits only the system actor', function (): void {
    $this->withBrand();

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(PruneUnattachedUploads::class, 7, true))->not->toThrow(Throwable::class)
        ->and(Artisan::all())->toHaveKey('media:prune-unattached');
});

it('is on the daily schedule', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'media:prune-unattached'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('40 3 * * *');
});
