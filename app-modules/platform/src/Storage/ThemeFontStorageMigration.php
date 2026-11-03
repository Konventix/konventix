<?php

declare(strict_types=1);

namespace Konventix\Platform\Storage;

use Konventix\Platform\Models\ThemeFont;

/**
 * The operator's font list for `storage:migrate` and `storage:doctor`
 * (ADR-0043, ADR-0074).
 *
 * Fonts are uploads and cannot be regenerated, unlike the theme stylesheet
 * (which lives in the database and heals itself), so a font stranded on a
 * removed disk is lost for good. Each row names its own disk, which is what
 * lets a half-migrated list keep serving. The list is short and
 * deployment-wide, so the doctor may check every file.
 */
final class ThemeFontStorageMigration implements ChecksStoredFiles, StorageMigration
{
    public function key(): string
    {
        return 'theme-fonts';
    }

    public function configuredDisk(): string
    {
        return (string) config('filesystems.media_disk', 'media');
    }

    /**
     * @return iterable<int, StorageRecord>
     */
    public function recordsOn(string $disk): iterable
    {
        foreach (ThemeFont::query()->where('disk', $disk)->lazyById(100) as $font) {
            yield $this->record($font);
        }
    }

    /**
     * @return array<string, int>
     */
    public function disksInUse(): array
    {
        return ThemeFont::query()
            ->selectRaw('disk, count(*) as total')
            ->groupBy('disk')
            ->pluck('total', 'disk')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    public function markMoved(string $recordId, string $disk): void
    {
        ThemeFont::query()->whereKey($recordId)->update(['disk' => $disk]);
    }

    /**
     * @return iterable<int, StorageRecord>
     */
    public function recordsWithMissingFiles(DiskResolver $disks): iterable
    {
        foreach (ThemeFont::query()->lazyById(100) as $font) {
            if ($disks->exists($font->disk) && ! $disks->filesystem($font->disk)->exists($font->path)) {
                yield $this->record($font);
            }
        }
    }

    private function record(ThemeFont $font): StorageRecord
    {
        return new StorageRecord(
            id: $font->getKey(),
            paths: [$font->path],
            label: $font->display_name,
        );
    }
}
