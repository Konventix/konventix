<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Events\NoticeAcknowledged;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Notices\NoticeAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Throwable;

/**
 * "I've got it" (D-NTF-04): the reaction for notices whose subject has none
 * of its own, and a reaction for every notice. The first acknowledgement
 * wins — one conditional UPDATE on the row, which waits for the tick's row
 * lock and re-evaluates — stops further stages (the clock is cleared, and
 * the tick treats an acknowledged notice as reacted to), and is shown to
 * the other recipients in their inbox and on the timeline ("acknowledged by
 * X at HH:MM"). A later acknowledgement changes nothing and is no error: it
 * answers the notice as the first one left it.
 *
 * Permission is being a viewer of the subject (`NoticeAccess`), and only
 * for a type that is `acknowledgeable` — Support's request notices are not:
 * their chain stops on the request's own reactions (D-NTF-04). A person
 * acknowledges for themselves (the inbox, the timeline); the signed mail link
 * dispatches as `messaging:acknowledge-link` for the account the signature
 * names — the signature vouches for who, the viewer rule still decides
 * whether.
 */
final class AcknowledgeNotice implements AuthorizesRows, AuthorizingAction
{
    public function __construct(private readonly NoticeAccess $access) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $notice = $arguments['notice'] ?? $arguments[0] ?? null;
        $userId = $arguments['userId'] ?? $arguments[1] ?? null;

        if (! $notice instanceof Notice || ! is_string($userId) || $userId === '') {
            return false;
        }

        if ($actor->type !== ActorType::System && $actor->id !== $userId) {
            return false;
        }

        // D-NTF-04: a type that keeps its subject's own reactions (Support)
        // cannot be acknowledged, by a person or through a link.
        return $this->access->canAcknowledge($notice, $userId);
    }

    /**
     * @param  'inbox'|'timeline'|'mail'  $via
     */
    public function handle(Notice $notice, string $userId, string $via = 'inbox'): Notice
    {
        return DB::transaction(function () use ($notice, $userId, $via): Notice {
            $won = Notice::query()
                ->whereKey($notice->getKey())
                ->whereNull('acknowledged_at')
                ->update([
                    'acknowledged_at' => CarbonImmutable::now(),
                    'acknowledged_by_user_id' => $userId,
                    'next_stage_at' => null,
                    'updated_at' => CarbonImmutable::now(),
                ]) === 1;

            $fresh = Notice::query()->whereKey($notice->getKey())->firstOrFail();

            if ($won) {
                $event = new NoticeAcknowledged(
                    noticeId: (string) $fresh->getKey(),
                    noticeType: $fresh->notice_type,
                    brandId: $fresh->brand_id,
                    subjectType: $fresh->subject_type,
                    subjectId: $fresh->subject_id,
                    userId: $userId,
                    via: $via,
                );

                DB::afterCommit(static function () use ($event): void {
                    try {
                        event($event);
                    } catch (Throwable $exception) {
                        Log::error('The audit event of a notice acknowledgement failed after it was committed.', [
                            'notice_id' => $event->noticeId,
                            'reason' => $exception->getMessage(),
                        ]);
                    }
                });
            }

            return $fresh;
        });
    }
}
