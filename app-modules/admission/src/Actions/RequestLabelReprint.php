<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The console's reprint (#655): a `reprint` job for one admission at a chosen
 * station of its event (a lost badge, a failed print). Same capability as the
 * PDF badge, `print-badge`. The ledger entry is written when the station
 * acknowledges, as for every label.
 */
final class RequestLabelReprint implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::PrintBadge;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(Admission $admission, LabelStation $station, string $requestedByUserId): LabelJob
    {
        if ($station->brand_id !== $admission->brand_id
            || $station->event_id !== $admission->event_id
            || ! $station->isUsableAt(now())) {
            throw ValidationException::withMessages([
                'stationId' => __('Choose an active label station of this event.'),
            ]);
        }

        $job = new LabelJob([
            'label_station_id' => $station->id,
            'event_id' => $admission->event_id,
            'admission_id' => $admission->id,
            'kind' => LabelJobKind::Reprint,
            'status' => LabelJobStatus::Pending,
            'requested_by_user_id' => $requestedByUserId,
        ]);
        $job->forceFill(['brand_id' => $admission->brand_id])->save();

        return $job;
    }
}
