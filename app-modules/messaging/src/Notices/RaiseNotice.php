<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Konventix\Messaging\Models\Notice;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Throwable;

/**
 * The one way a module tells the orga about something (D-NTF-02): it
 * replaces the `foreach ($holders as $id) SendMessage` loops. The module
 * names the type, the subject and a dedupe key; Messaging decides who hears
 * about it, when, and how often.
 *
 * In order:
 * 1. the type must be registered and be about this kind of subject, and the
 *    subject's `NoticeSubject` must be registered — a programming error
 *    throws, it is not swallowed;
 * 2. the operator's delivery mode for the type (D-NTF-05): `Off` records
 *    and sends nothing;
 * 3. the notice row is inserted once per `(type, dedupe key)` — a second
 *    raise with the same key, concurrent or a week later, is a no-op that
 *    answers `duplicate: true` (D-ESC-10);
 * 4. `DailySummary` stops there: the row is the summary entry (D-NTF-07);
 *    `InAppOnly` reaches stage 1 at once on the in-app channel; `Chain`
 *    reaches stage 1 at once when it is due now (delay 0, or night pause by
 *    day), and otherwise arms the clock for `messaging:advance-notices`.
 *
 * Nothing that goes wrong while stage 1 is sent fails the caller: the runner
 * has re-armed the clock (never before a delayed stage 1 is due), the
 * failure is logged, and the tick retries. Called inside the caller's
 * transaction it shares that transaction: a caller that rolls back raised
 * nothing, and the sends dispatch only after the commit (SendMessage).
 *
 * System-only (ADR-0015, `SystemOnly`): a module's listener or command
 * dispatches it as its own `Actor::system('<module>:<what>')`; a module's
 * Action may compose it with `->handle()`.
 */
final class RaiseNotice implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly NoticeTypeRegistry $types,
        private readonly ChainStages $stages,
        private readonly NoticeStageRunner $runner,
    ) {}

    public function handle(NoticeRequest $request): RaisedNotice
    {
        $type = $this->types->get($request->typeKey);

        if (! $type->isAbout($request->subjectType)) {
            throw new InvalidArgumentException(sprintf(
                'Notice type [%s] is about [%s] subjects, not [%s].',
                $type->key,
                $type->subjectType,
                $request->subjectType,
            ));
        }

        if ($this->types->subjectClassFor($request->subjectType) === null) {
            throw new InvalidArgumentException(sprintf('No notice subject [%s] is registered (D-NTF-02).', $request->subjectType));
        }

        $dedupeKey = trim($request->dedupeKey);

        if ($dedupeKey === '' || strlen($dedupeKey) > 255) {
            throw new InvalidArgumentException('A notice needs a dedupe key of 1 to 255 characters.');
        }

        $operatorId = $this->stages->operatorIdFor($request->brandId, $request->operatorId);

        if ($operatorId === null) {
            Log::warning('A notice was raised where no operator can be resolved; nothing was recorded.', [
                'type' => $type->key,
                'brand_id' => $request->brandId,
            ]);

            return new RaisedNotice(null, $type->defaultDelivery);
        }

        $delivery = $this->stages->deliveryFor($operatorId, $type);

        if ($delivery === NoticeDelivery::Off) {
            return new RaisedNotice(null, $delivery);
        }

        $id = (string) Str::ulid();
        $now = CarbonImmutable::now();
        $raisedAt = $request->occurredAt !== null && $request->occurredAt->lessThan($now) ? $request->occurredAt : $now;

        // ON CONFLICT DO NOTHING: a concurrent raise of the same key waits for
        // this one and then inserts nothing, without aborting its transaction.
        $inserted = DB::table('messaging_notices')->insertOrIgnore([
            'id' => $id,
            'notice_type' => $type->key,
            'operator_id' => $operatorId,
            'brand_id' => $request->brandId,
            'subject_type' => $request->subjectType,
            'subject_id' => $request->subjectId,
            'dedupe_key' => $dedupeKey,
            'delivery_mode' => $delivery->value,
            'stage_reached' => 0,
            'payload' => json_encode($request->payload->toArray(), JSON_THROW_ON_ERROR),
            'created_at' => $raisedAt,
            'updated_at' => $now,
        ]);

        if ($inserted === 0) {
            $existing = Notice::query()->where('notice_type', $type->key)->where('dedupe_key', $dedupeKey)->first();

            return new RaisedNotice($existing?->getKey(), $existing->delivery_mode ?? $delivery, duplicate: true);
        }

        if ($delivery === NoticeDelivery::DailySummary) {
            return new RaisedNotice($id, $delivery);
        }

        $notice = Notice::query()->findOrFail($id);

        try {
            $due = $delivery === NoticeDelivery::InAppOnly ? null : $this->runner->firstDueAt($notice);

            if ($due === null || $due->lessThanOrEqualTo(CarbonImmutable::now())) {
                $this->runner->advance($notice);
            } else {
                // Guarded: never overwrite a clock or a stage another writer set.
                Notice::query()
                    ->whereKey($id)
                    ->where('stage_reached', 0)
                    ->whereNull('next_stage_at')
                    ->update(['next_stage_at' => $due]);
            }
        } catch (Throwable $exception) {
            // The runner re-armed a stage that failed inside it; a failure
            // before it (reading stage 1's due time) leaves no clock, and
            // without one the tick would never look at this notice again.
            $this->runner->armRetry($notice);

            Log::error('Stage 1 of a new notice failed; the notice tick retries it.', [
                'notice_id' => $id,
                'type' => $type->key,
                'reason' => $exception->getMessage(),
            ]);
        }

        return new RaisedNotice($id, $delivery);
    }
}
