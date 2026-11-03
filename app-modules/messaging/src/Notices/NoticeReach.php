<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;

/**
 * Whom a notice type reaches, asked by the module that raised it (#649 AP4):
 * how far a subject's notice has come, and whom stage 1 of the type's chain
 * would reach right now. Read-only, ids only; names stay Platform's
 * `UserDirectory`'s business.
 *
 * Support uses both for D-ESC-06: a reporter's reply goes to the people the
 * chain reached so far, waits while a delayed stage 1 is pending, and —
 * for a request whose chain never reached anybody (it predates the chains, or
 * a reaction stopped it before stage 1) — to stage 1's people instead.
 */
final class NoticeReach
{
    public function __construct(
        private readonly NoticeTypeRegistry $types,
        private readonly ChainStages $stages,
    ) {}

    /**
     * The newest notice of this type about the subject, or null when none
     * was raised (or the operator had the type switched off).
     */
    public function progressOf(string $typeKey, string $subjectType, string $subjectId): ?NoticeProgress
    {
        /** @var Notice|null $notice */
        $notice = Notice::query()
            ->where('notice_type', $typeKey)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($notice === null) {
            return null;
        }

        $positions = [];
        $notified = [];

        foreach (NoticeStageRun::query()->where('notice_id', $notice->getKey())->orderBy('stage_position')->get(['stage_position', 'notified_user_ids']) as $run) {
            $positions[] = $run->stage_position;
            $notified = [...$notified, ...$run->notified_user_ids];
        }

        return new NoticeProgress(
            noticeId: (string) $notice->getKey(),
            operatorId: $notice->operator_id,
            brandId: $notice->brand_id,
            reachedPositions: $positions,
            notifiedUserIds: array_values(array_unique($notified)),
            nextStageAt: $notice->next_stage_at,
            acknowledged: $notice->isAcknowledged(),
        );
    }

    /**
     * The people the first stage of the type's chain that applies on this
     * brand names now (configured, or the type's default chain): named
     * people, group members, role and capability holders, operator admins and
     * whoever is on call. Not filtered by who can see the subject — the caller
     * applies its own viewers. Empty when the type is unknown, no operator
     * can be resolved, or the chain has no stage for the brand.
     *
     * @return list<string>
     */
    public function firstStageUserIds(string $typeKey, ?string $brandId, ?string $operatorId = null): array
    {
        if (! $this->types->has($typeKey)) {
            return [];
        }

        $operatorId = $this->stages->operatorIdFor($brandId, $operatorId);

        if ($operatorId === null) {
            return [];
        }

        $first = $this->stages->nextApplicable($this->stages->effective($operatorId, $this->types->get($typeKey)), $brandId, 0);

        return $first === null ? [] : $this->stages->resolve($first, $operatorId, $brandId, CarbonImmutable::now())->everyone();
    }
}
