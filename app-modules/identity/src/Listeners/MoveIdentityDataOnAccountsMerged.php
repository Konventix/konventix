<?php

declare(strict_types=1);

namespace Konventix\Identity\Listeners;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\ConsoleOidcRoleGrant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Accounts\AfterMergeCommit;
use Konventix\Platform\Media\MediaLibrary;
use Spatie\Permission\PermissionRegistrar;

/**
 * #285 (spec B8, operator 2026-10-05): Identity's own part of a merge
 * beyond the sign-in methods — brand memberships and role assignments.
 * Runs inside the merge transaction; ungated; idempotent (a second delivery
 * finds nothing on the closed account).
 *
 * Memberships: unique `(user_id, brand_id)`. On a shared brand the
 * survivor's row stays; an avatar or banner it lacks is taken over from the
 * closed account's row together with its `MediaUsage`; the earlier
 * `first_seen_at` wins. The closed row's usages are released before it goes.
 *
 * Roles: spatie's pivots, filtered on the User morph class so an API token's
 * roles (same table, ADR-0073) are never touched. A `(brand_id, role_id)`
 * both accounts hold is kept once — the primary key would refuse a second.
 * Spatie's permission cache is forgotten after the commit (not in a preview).
 *
 * Console OIDC grants (#534, ADR-0083): the closed account's records of the
 * roles single sign-on handed out follow the roles to the survivor, so the
 * survivor's next sign-on still revokes them when the group is gone. A grant
 * the survivor already has for that role collapses into the survivor's; a
 * role the survivor holds by hand (no record of its own) stays hand-assigned,
 * so the moved record is dropped rather than letting single sign-on take
 * away what a person gave.
 */
final class MoveIdentityDataOnAccountsMerged
{
    private const string MODULE = 'identity';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);

        $this->moveMemberships($event, $report);
        // Before the role pivots move: whether the survivor held a role by
        // hand is read from its own rows, which the move would change.
        $this->moveConsoleOidcGrants($event);
        $this->movePivot(config('permission.table_names.model_has_roles'), 'role_id', 'Role assignments', 'Role held by both accounts', 'The surviving account keeps the role once.', $event, $report);
        $this->movePivot(config('permission.table_names.model_has_permissions'), 'permission_id', 'Direct permissions', 'Permission held by both accounts', 'The surviving account keeps the permission once.', $event, $report);

        // Spatie caches every role and permission assignment; a stale entry
        // would keep answering for the closed account. A cache forget cannot
        // be rolled back, so not in a preview — and only once the merge commits.
        if (! $report->isDryRun()) {
            AfterMergeCommit::run(static fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
        }
    }

    private function moveMemberships(AccountsMerged $event, AccountMergeReport $report): void
    {
        $media = app(MediaLibrary::class);

        $kept = BrandMembership::withoutBrandScope()
            ->where('user_id', $event->survivingUserId)
            ->get()
            ->keyBy('brand_id');

        $moved = 0;

        foreach (BrandMembership::withoutBrandScope()->where('user_id', $event->mergedUserId)->get() as $closed) {
            $survivor = $kept->get($closed->brand_id);

            if ($survivor === null) {
                $closed->forceFill(['user_id' => $event->survivingUserId])->save();
                $moved++;

                continue;
            }

            $fill = [];

            foreach (['avatar_media_id', 'banner_media_id'] as $column) {
                $image = $closed->getAttribute($column);

                if ($image === null) {
                    continue;
                }

                $media->releaseUsage($image, 'identity', 'membership', $closed->getKey());

                if ($survivor->getAttribute($column) === null) {
                    $fill[$column] = $image;
                    $media->recordUsage($image, 'identity', 'membership', $survivor->getKey());
                }
            }

            $tookImages = $fill !== [];

            if ($closed->first_seen_at->lt($survivor->first_seen_at)) {
                $fill['first_seen_at'] = $closed->first_seen_at;
            }

            if ($fill !== []) {
                $survivor->forceFill($fill)->save();
            }

            $closed->delete();

            $report->conflict(self::MODULE, 'Brand membership on the same brand', $tookImages
                ? "Kept the surviving account's membership and took over the closed account's images where it had none."
                : "Kept the surviving account's membership.");
        }

        $report->record(self::MODULE, 'Brand memberships', $moved);
    }

    private function moveConsoleOidcGrants(AccountsMerged $event): void
    {
        $type = (new User)->getMorphClass();
        $survivorHolds = DB::table(config('permission.table_names.model_has_roles'))
            ->where('model_type', $type)
            ->where('model_id', $event->survivingUserId)
            ->pluck('role_id')
            ->map(strval(...))
            ->all();

        foreach (ConsoleOidcRoleGrant::query()->where('user_id', $event->mergedUserId)->get() as $grant) {
            // Held by the survivor already: its own record (collision) or
            // none at all (by hand) — either way the moved record goes.
            if (in_array((string) $grant->role_id, $survivorHolds, true)) {
                $grant->delete();

                continue;
            }

            $grant->forceFill(['user_id' => $event->survivingUserId])->save();
        }
    }

    private function movePivot(string $table, string $pivot, string $label, string $conflictLabel, string $resolution, AccountsMerged $event, AccountMergeReport $report): void
    {
        $type = (new User)->getMorphClass();

        $closedRows = fn (): Builder => DB::table($table)
            ->where('model_type', $type)
            ->where('model_id', $event->mergedUserId);

        $shared = $closedRows()->whereExists(fn (Builder $query) => $query
            ->selectRaw('1')
            ->from($table.' as kept')
            ->whereColumn('kept.brand_id', $table.'.brand_id')
            ->whereColumn('kept.'.$pivot, $table.'.'.$pivot)
            ->where('kept.model_type', $type)
            ->where('kept.model_id', $event->survivingUserId));

        $duplicates = (clone $shared)->count();

        if ($duplicates > 0) {
            $shared->delete();

            for ($i = 0; $i < $duplicates; $i++) {
                $report->conflict(self::MODULE, $conflictLabel, $resolution);
            }
        }

        $report->record(self::MODULE, $label, $closedRows()->update(['model_id' => $event->survivingUserId]));
    }
}
