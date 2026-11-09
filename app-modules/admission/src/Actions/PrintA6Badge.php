<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Documents\A6BadgeSource;
use Konventix\Admission\Documents\InvalidA6Pdf;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\EvaluateAdmissionValidity;
use Konventix\Admission\Support\RecordBadgeIssuance;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The console prints one ticket's A6 badge (#759, D-BDG-26): the staff may
 * always, also where the rules say no A6 (the console notice says so first and
 * this leaves an audit entry naming the override). The PDF carries nothing of
 * the holder, so what is written is the ledger line (medium a6, route console).
 * A ticket that is not valid gets none, as for a label reprint.
 *
 * Returns the PDF bytes; nothing is stored.
 */
final class PrintA6Badge implements AuthorizesRows, AuthorizingAction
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
     * @throws InvalidA6Pdf
     */
    public function handle(Admission $admission, ?string $issuedByUserId): string
    {
        if (! (new EvaluateAdmissionValidity)->handle($admission)) {
            throw new InvalidA6Pdf(__('Only a valid ticket can have its badge printed.'));
        }

        $source = app(A6BadgeSource::class);
        $mediaId = $source->mediaIdFor($admission) ?? throw new InvalidA6Pdf(__('No A6 badge PDF is uploaded for this ticket.'));
        $bytes = $source->copies($admission, $mediaId, 1);

        app(RecordBadgeIssuance::class)->handle($admission, BadgeMedium::A6, BadgeRoute::Console, $mediaId, $issuedByUserId);

        if (! app(BadgePolicy::class)->a6For($admission)['enabled']) {
            AfterCommit::dispatch(new AdmissionActionRecorded('admission.a6-printed-against-rule', $admission->id, $admission->brand_id, [
                'event_id' => $admission->event_id,
                'route' => BadgeRoute::Console->value,
            ]));
        }

        return $bytes;
    }
}
