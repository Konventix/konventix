<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Actions\Interactions\Concerns\ActsAsTheParticipant;
use Konventix\Platform\Actions\Interactions\Concerns\FilesReports;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;

/**
 * A report (D-INT-06) on a subject — `Report::onSubject()` until step 5 (R58). At most once per person and target;
 * see `FilesReports`.
 */
final class ReportSubject implements AuthorizesRows, AuthorizingAction
{
    use ActsAsTheParticipant, FilesReports;

    public function __construct(private readonly Counters $counters) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isTheParticipant($actor, $arguments[1] ?? null);
    }

    public function handle(Subject $subject, Authenticatable $reporter, ReportReason $reason, ?string $note): void
    {
        if (! $subject->allows(InteractionKind::Report) || ! $subject->canInteract($reporter)) {
            throw InteractionRefused::notAllowed();
        }

        // The owner of a subject (a profile's person) never reports it. `canInteract`
        // cannot carry this: it also gates the comments the owner may write on their
        // own wall, so the refusal lives here, on the subject's declared owner.
        if ($subject->ownerId() === (string) $reporter->getAuthIdentifier()) {
            throw InteractionRefused::notAllowed();
        }

        $this->fileReport($subject->brandId, $reporter, $subject->module(), $subject->typeKey(), $subject->id, $subject->describe()->eventId, $reason, $note,
            fn () => $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId));
    }
}
