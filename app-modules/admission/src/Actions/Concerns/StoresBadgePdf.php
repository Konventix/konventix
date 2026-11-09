<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Documents\A6BadgeDocument;
use Konventix\Admission\Documents\InvalidA6Pdf;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\StoreMediaUpload;

/**
 * Puts an A6 badge PDF on a rule level, or takes it off (#759, D-BDG-14): the
 * file is checked first (two A6 pages, turned the same way), kept in the
 * brand's media library, and referenced from the rule row by its ULID with a
 * media usage, so the library refuses to delete a file a badge prints
 * (ADR-0035). The replaced file stays in the library, unreferenced.
 */
trait StoresBadgePdf
{
    /**
     * @throws ValidationException
     */
    private function storePdf(string $brandId, string $scope, string $key, ?string $eventId, UploadedFile $file, ?string $userId): string
    {
        $bytes = (string) file_get_contents((string) $file->getRealPath());

        try {
            app(A6BadgeDocument::class)->inspect($bytes);
        } catch (InvalidA6Pdf $invalid) {
            throw ValidationException::withMessages(['file' => $invalid->getMessage()]);
        }

        $item = app(StoreMediaUpload::class)->handle($brandId, $file, null, $userId);
        $library = app(MediaLibrary::class);

        $rule = BadgeRule::withoutBrandScope()->where('brand_id', $brandId)->where('rule_key', $key)->first() ?? new BadgeRule;
        $previous = $rule->a6_media_id;

        $rule->fill(['rule_key' => $key, 'scope' => $scope, 'event_id' => $eventId, 'a6_media_id' => (string) $item->getKey()]);
        $rule->forceFill(['brand_id' => $brandId])->save();

        if ($previous !== null) {
            $library->releaseUsage($previous, 'admission', 'badge_a6', (string) $rule->getKey());
        }

        $library->recordUsage((string) $item->getKey(), 'admission', 'badge_a6', (string) $rule->getKey());

        return (string) $item->getKey();
    }

    private function removePdf(string $brandId, string $key): bool
    {
        $rule = BadgeRule::withoutBrandScope()->where('brand_id', $brandId)->where('rule_key', $key)->first();

        if ($rule === null || $rule->a6_media_id === null) {
            return false;
        }

        app(MediaLibrary::class)->releaseUsage($rule->a6_media_id, 'admission', 'badge_a6', (string) $rule->getKey());
        $rule->forceFill(['a6_media_id' => null]);

        $inherits = $rule->label_enabled === null && $rule->fields === null && $rule->a6_enabled === null && $rule->a6_routes === null;

        $inherits ? $rule->delete() : $rule->save();

        return true;
    }
}
