<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Sponsoring\Actions\Concerns\GuardsSponsorLogos;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Events\SponsoringActionRecorded;
use Konventix\Sponsoring\Exceptions\SponsorInUse;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Support\SponsorReferences;

/**
 * D-SPO-05, D-CSP-08: a sponsor goes only while nothing shows it — no
 * event's or competition's selection, no prize, no page block. Otherwise the answer is "deactivate it",
 * which keeps past events intact (D-SPO-04).
 *
 * The check runs under a lock on the sponsor's row, and `SyncEventSponsors`
 * locks the sponsors it selects: a selection saved at the same moment either
 * lands first and is seen here, or waits and then finds the id gone — it
 * can never be cascaded away unseen by `event_sponsors.sponsor_id`. A
 * competition's selection is locked the same way (`SyncCompetitionSponsors`);
 * a prize saved at the same moment is not — Competition's rows are out of
 * reach — and may keep a dangling id, which renders as a prize without its
 * sponsor. A page
 * saved at the same moment is not locked: it may keep a dangling id, which
 * renders nothing and shows as an unknown sponsor in the block editor.
 *
 * The refusal is `SponsorInUse`: a form error in the console, a 409 `in_use`
 * on the token API (#664). The `sponsoring.sponsor-deleted` audit entry
 * follows the commit.
 */
final class DeleteSponsor implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsSponsorLogos;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSponsors;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly MediaLibrary $media,
        private readonly SponsorReferences $references,
    ) {}

    public function handle(Sponsor $sponsor): void
    {
        DB::transaction(function () use ($sponsor): void {
            $locked = Sponsor::withoutBrandScope()->whereKey($sponsor->getKey())->lockForUpdate()->first() ?? $sponsor;

            if ($this->references->isReferenced($sponsor)) {
                throw SponsorInUse::make();
            }

            foreach ($this->logosOf($locked) as $mediaId) {
                $this->media->releaseUsage($mediaId, 'sponsoring', 'sponsor', (string) $sponsor->getKey());
            }

            $sponsor->delete();

            AfterCommit::dispatch(new SponsoringActionRecorded('sponsoring.sponsor-deleted', (string) $sponsor->getKey(), $sponsor->brand_id, ['name' => $sponsor->name]));
        });
    }
}
