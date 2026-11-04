<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\TestLabelRequested;
use Konventix\Admission\Labels\BadgeFields;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * "Print test label" (#655): a `test` job with sample fields and no admission,
 * for bringing a station up before anybody arrives. It carries no personal
 * data and writes no ledger line when acknowledged.
 */
final class RequestTestLabel implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(LabelStation $station, string $requestedByUserId): LabelJob
    {
        if (! $station->isUsableAt(now())) {
            throw ValidationException::withMessages([
                'stationId' => __('This label station is revoked or expired.'),
            ]);
        }

        $job = new LabelJob([
            'label_station_id' => $station->id,
            'event_id' => $station->event_id,
            'admission_id' => null,
            'kind' => LabelJobKind::Test,
            'status' => LabelJobStatus::Pending,
            'test_fields' => BadgeFields::sample()->toArray(),
            'requested_by_user_id' => $requestedByUserId,
        ]);
        $job->forceFill(['brand_id' => $station->brand_id])->save();

        $this->announce(new TestLabelRequested(
            stationId: $station->id,
            jobId: $job->id,
            eventId: $station->event_id,
            brandId: $station->brand_id,
            actorUserId: $requestedByUserId,
            label: $station->label,
        ));

        return $job;
    }
}
