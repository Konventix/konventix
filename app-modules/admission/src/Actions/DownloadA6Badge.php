<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Documents\A6BadgeSource;
use Konventix\Admission\Documents\InvalidA6Pdf;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Support\RecordBadgeIssuance;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The holder or the buyer downloads the A6 badge (#759, D-BDG-15, D-BDG-25):
 * only where the ticket's rules name the route `download` and a PDF is
 * uploaded, otherwise the route is refused (a 404 for the controller). The
 * first download counts as issued and is the ledger line (route download);
 * later downloads write nothing, so a visitor fetching it twice is no reprint.
 * The PDF carries nothing personal.
 */
final class DownloadA6Badge implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $admission = $arguments[0] ?? $arguments['admission'] ?? null;

        return $actor->type === ActorType::User
            && $admission instanceof Admission
            && $admission->state !== AdmissionState::Revoked
            && ($admission->holder_user_id === $actor->id || $admission->buyer_user_id === $actor->id);
    }

    /**
     * @throws InvalidA6Pdf when the rules give this ticket no download
     */
    public function handle(Admission $admission, string $userId): string
    {
        if (! app(BadgePolicy::class)->a6Allows($admission, BadgeRoute::Download)) {
            throw new InvalidA6Pdf(__('This ticket has no badge to download.'));
        }

        $source = app(A6BadgeSource::class);
        $mediaId = $source->mediaIdFor($admission) ?? throw new InvalidA6Pdf(__('This ticket has no badge to download.'));
        $bytes = $source->copies($admission, $mediaId, 1);

        $downloaded = BadgeIssuance::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('admission_id', $admission->id)
            ->where('medium', BadgeMedium::A6->value)
            ->where('route', BadgeRoute::Download->value)
            ->exists();

        if (! $downloaded) {
            app(RecordBadgeIssuance::class)->handle($admission, BadgeMedium::A6, BadgeRoute::Download, $mediaId, $userId);
        }

        return $bytes;
    }
}
