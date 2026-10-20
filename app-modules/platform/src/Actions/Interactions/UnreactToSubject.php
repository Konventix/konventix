<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Interactions\Concerns\ActsAsTheParticipant;
use Konventix\Platform\Actions\Interactions\Concerns\WritesReactions;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Events\ReactionChanged;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\Subject;

/**
 * Takes a like back (D-INT-04), from a subject — `Unreact::onSubject()` until step 5 (R58). Always allowed for something the person can
 * reach; a second press finds nothing to delete and answers the same count
 * without an event.
 */
final class UnreactToSubject implements AuthorizesRows, AuthorizingAction
{
    use ActsAsTheParticipant, WritesReactions;

    public function __construct(private readonly Counters $counters) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isTheParticipant($actor, $arguments[1] ?? null);
    }

    public function handle(Subject $subject, Authenticatable $user): int
    {
        return DB::transaction(function () use ($subject, $user): int {
            $removed = $this->deleteReaction($user, $subject->module(), $subject->typeKey(), $subject->id);
            $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId);
            $count = (int) DB::table('interaction_subject_counters')->where('module', $subject->module())->where('subject_type', $subject->typeKey())->where('subject_id', $subject->id)->value('reaction_count');

            if ($removed) {
                AfterCommit::dispatch(new ReactionChanged($subject->brandId, $subject->module(), $subject->typeKey(), $subject->id, false, $count));
            }

            return $count;
        });
    }
}
