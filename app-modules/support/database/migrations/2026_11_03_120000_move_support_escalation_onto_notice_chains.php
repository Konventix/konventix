<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const string TYPE = 'support.request-opened';

    private const string SUBJECT_TYPE = 'support_request';

    /**
     * #649 AP4 (D-NTF-01, ADR-0095): Support's escalation (#464) moves onto
     * Messaging's notice chains with unchanged behaviour. This copies what
     * 0.36 holds into Messaging's tables, once per operator and request:
     *
     * 1. **Groups** (#495) become notice groups with the same ids, members
     *    included. A name the operator already uses there (case-insensitive)
     *    takes the members instead of a second group.
     * 2. **Stages** become the operator's chain for `support.request-opened`
     *    with the same ids, positions, delays, night pauses, people, groups
     *    and roles — unless the operator already has a chain for the type, in
     *    which case that chain wins and nothing is merged into it.
     * 3. **Requests with an escalation** (a reached stage or a pending clock)
     *    become one notice each, raised at the request's creation, with its
     *    reached stages as stage runs (same ids, times and id lists), so the
     *    timeline on the request stays visible.
     * 4. **In-flight clocks move**: `escalation_stage` becomes the notice's
     *    `stage_reached`, `next_escalation_at` its `next_stage_at`, and the
     *    legacy clock is cleared — a request keeps escalating, exactly once:
     *    an old scheduler still running during the rollout finds nothing due.
     *
     * A data migration across the boundary (ADR-0004) because it is the one
     * moment both shapes exist; it is Support's, since Support is what moves.
     * Messaging's models are not used: the query builder, like the grant
     * migration does. Additive and idempotent — every insert ignores what is
     * already there (unique keys: ids, `(notice_type, dedupe_key)`,
     * `(notice_id, stage_position)`), so a second run changes nothing.
     *
     * The `support_escalation_*` tables and `support_request_escalations`
     * are neither dropped nor emptied: they are what a rollback to 0.36 reads,
     * until 0.38.0 drops them. `down()` puts the clocks back for that case.
     */
    public function up(): void
    {
        if (! Schema::hasTable('messaging_notices') || ! Schema::hasTable('support_request_escalations')) {
            return;
        }

        DB::transaction(function (): void {
            $groupIds = $this->copyGroups();
            $this->copyStages($groupIds);
            $this->copyEscalations();
        });
    }

    /**
     * Rollback to 0.36: the clocks and the stages reached under 0.37 go back
     * to Support's columns and rows, and the copies of this migration (the
     * notices about requests, the chain of the type) are removed. Notice
     * groups stay: another type's chain may name them now.
     */
    public function down(): void
    {
        if (! Schema::hasTable('messaging_notices') || ! Schema::hasTable('support_request_escalations')) {
            return;
        }

        DB::transaction(function (): void {
            $notices = DB::table('messaging_notices')
                ->where('notice_type', self::TYPE)
                ->where('subject_type', self::SUBJECT_TYPE)
                ->whereIn('subject_id', DB::table('support_requests')->select('id'))
                ->get(['id', 'subject_id', 'stage_reached', 'next_stage_at']);

            foreach ($notices as $notice) {
                foreach (DB::table('messaging_notice_stage_runs')->where('notice_id', $notice->id)->get() as $run) {
                    DB::table('support_request_escalations')->insertOrIgnore([
                        'id' => $run->id,
                        'support_request_id' => $notice->subject_id,
                        'stage_position' => $run->stage_position,
                        'notified_user_ids' => $run->notified_user_ids,
                        'skipped_user_ids' => $run->skipped_user_ids,
                        'escalated_at' => $run->reached_at,
                    ]);
                }

                $legacyStage = (int) DB::table('support_requests')->where('id', $notice->subject_id)->value('escalation_stage');

                DB::table('support_requests')->where('id', $notice->subject_id)->update([
                    'escalation_stage' => max($legacyStage, (int) $notice->stage_reached),
                    'next_escalation_at' => $notice->next_stage_at,
                ]);
            }

            DB::table('messaging_notices')->where('notice_type', self::TYPE)->delete();
            DB::table('messaging_chain_stages')->where('notice_type', self::TYPE)->delete();
        });
    }

    /**
     * @return array<string, string> Support group id => notice group id
     */
    private function copyGroups(): array
    {
        $map = [];

        foreach (DB::table('support_escalation_groups')->orderBy('created_at')->orderBy('id')->get() as $group) {
            DB::table('messaging_notice_groups')->insertOrIgnore([
                'id' => $group->id,
                'operator_id' => $group->operator_id,
                'name' => $group->name,
                'created_at' => $group->created_at,
                'updated_at' => $group->updated_at,
            ]);

            $target = DB::table('messaging_notice_groups')->where('id', $group->id)->value('id')
                ?? DB::table('messaging_notice_groups')
                    ->where('operator_id', $group->operator_id)
                    ->whereRaw('lower(name) = lower(?)', [$group->name])
                    ->value('id');

            if (! is_string($target)) {
                continue;
            }

            $map[(string) $group->id] = $target;

            DB::table('messaging_notice_group_members')->insertOrIgnore(DB::table('support_escalation_group_members')
                ->where('group_id', $group->id)
                ->pluck('user_id')
                ->map(fn (mixed $userId): array => ['group_id' => $target, 'user_id' => $userId])
                ->all());
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $groupIds
     */
    private function copyStages(array $groupIds): void
    {
        $stagesByOperator = DB::table('support_escalation_stages')->orderBy('position')->get()->groupBy('operator_id');

        foreach ($stagesByOperator as $operatorId => $stages) {
            $chained = DB::table('messaging_chain_stages')
                ->where('operator_id', $operatorId)
                ->where('notice_type', self::TYPE)
                ->exists();

            if ($chained) {
                continue;
            }

            foreach ($stages as $stage) {
                DB::table('messaging_chain_stages')->insert([
                    'id' => $stage->id,
                    'operator_id' => $operatorId,
                    'notice_type' => self::TYPE,
                    'position' => $stage->position,
                    'delay_minutes' => $stage->delay_minutes,
                    'pause_at_night' => $stage->pause_at_night,
                    'brand_ids' => null,
                    'includes_on_call' => false,
                    'created_at' => $stage->created_at,
                    'updated_at' => $stage->updated_at,
                ]);

                DB::table('messaging_chain_stage_members')->insert(DB::table('support_escalation_stage_members')
                    ->where('stage_id', $stage->id)
                    ->pluck('user_id')
                    ->map(fn (mixed $userId): array => ['stage_id' => $stage->id, 'user_id' => $userId])
                    ->all());

                DB::table('messaging_chain_stage_roles')->insert(DB::table('support_escalation_stage_roles')
                    ->where('stage_id', $stage->id)
                    ->pluck('role_key')
                    ->map(fn (mixed $roleKey): array => ['stage_id' => $stage->id, 'role_key' => $roleKey])
                    ->all());

                DB::table('messaging_chain_stage_groups')->insertOrIgnore(DB::table('support_escalation_stage_groups')
                    ->where('stage_id', $stage->id)
                    ->pluck('group_id')
                    ->filter(fn (mixed $groupId): bool => isset($groupIds[(string) $groupId]))
                    ->map(fn (mixed $groupId): array => ['stage_id' => $stage->id, 'group_id' => $groupIds[(string) $groupId]])
                    ->values()
                    ->all());
            }
        }
    }

    private function copyEscalations(): void
    {
        $consoleOperatorId = DB::table('brands')->orderBy('created_at')->orderBy('id')->value('operator_id');
        $now = CarbonImmutable::now();

        $requests = DB::table('support_requests')
            ->leftJoin('brands', 'brands.id', '=', 'support_requests.filed_on_brand_id')
            ->where(fn ($query) => $query
                ->whereNotNull('support_requests.next_escalation_at')
                ->orWhereExists(fn ($exists) => $exists
                    ->select(DB::raw(1))
                    ->from('support_request_escalations')
                    ->whereColumn('support_request_escalations.support_request_id', 'support_requests.id')))
            ->orderBy('support_requests.created_at')
            ->get([
                'support_requests.id',
                'support_requests.filed_on_brand_id',
                'support_requests.escalation_stage',
                'support_requests.next_escalation_at',
                'support_requests.created_at',
                'brands.operator_id',
            ]);

        foreach ($requests as $request) {
            $operatorId = $request->filed_on_brand_id === null ? $consoleOperatorId : $request->operator_id;

            if (! is_string($operatorId)) {
                continue;
            }

            $dedupeKey = 'request:'.$request->id;

            DB::table('messaging_notices')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'notice_type' => self::TYPE,
                'operator_id' => $operatorId,
                'brand_id' => $request->filed_on_brand_id,
                'subject_type' => self::SUBJECT_TYPE,
                'subject_id' => $request->id,
                'dedupe_key' => $dedupeKey,
                'delivery_mode' => 'chain',
                'stage_reached' => $request->escalation_stage,
                'next_stage_at' => $request->next_escalation_at,
                // Ids only: every stage builds its payload fresh from the
                // request (`RequestNoticeSubject`), never from this copy.
                'payload' => json_encode(['reference' => Str::upper(Str::substr((string) $request->id, -8))], JSON_THROW_ON_ERROR),
                'created_at' => $request->created_at ?? $now,
                'updated_at' => $now,
            ]);

            $noticeId = DB::table('messaging_notices')
                ->where('notice_type', self::TYPE)
                ->where('dedupe_key', $dedupeKey)
                ->value('id');

            DB::table('messaging_notice_stage_runs')->insertOrIgnore(DB::table('support_request_escalations')
                ->where('support_request_id', $request->id)
                ->orderBy('stage_position')
                ->get()
                ->map(fn (object $row): array => [
                    'id' => $row->id,
                    'notice_id' => $noticeId,
                    'stage_position' => $row->stage_position,
                    'notified_user_ids' => $row->notified_user_ids,
                    'skipped_user_ids' => $row->skipped_user_ids,
                    'on_call_gap' => false,
                    'reached_at' => $row->escalated_at,
                ])
                ->all());

            // The clock moved: an old scheduler during the rollout must not
            // fire the stage the chain's tick fires next.
            DB::table('support_requests')->where('id', $request->id)->update(['next_escalation_at' => null]);
        }
    }
};
