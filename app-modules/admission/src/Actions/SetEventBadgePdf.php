<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\StoresBadgePdf;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An event's own A6 badge PDF (#759, D-BDG-14, D-BDG-18): it goes before the
 * brand's. Behind `admission.manage-badge-rules`, like the event's other badge
 * rules. `null` removes it, and the event falls back to the brand's PDF.
 */
final class SetEventBadgePdf implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use StoresBadgePdf;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBadgeRules;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(EventSummary $event, ?UploadedFile $file, ?string $userId): void
    {
        $key = BadgeRule::keyFor(BadgeRule::EVENT, $event->event_id);

        DB::transaction(function () use ($event, $key, $file, $userId): void {
            $mediaId = null;

            if ($file === null) {
                $this->removePdf($event->brand_id, $key);
            } else {
                $mediaId = $this->storePdf($event->brand_id, BadgeRule::EVENT, $key, $event->event_id, $file, $userId);
            }

            AfterCommit::dispatch(new AdmissionActionRecorded($file === null ? 'admission.badge-pdf-removed' : 'admission.badge-pdf-set', $event->event_id, $event->brand_id, [
                'level' => 'event',
                'media_id' => $mediaId,
            ]));
        });
    }
}
