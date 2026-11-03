<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

use Konventix\Messaging\Notices\NoticeSubjectRef;
use Spatie\LaravelData\Data;

/**
 * What a notice is about, answered by the module that owns it (D-NTF-02),
 * one implementation per subject kind, registered with
 * `NoticeTypeRegistry::registerSubject()`. Messaging asks; it never reads the
 * module's tables (ADR-0004).
 *
 * - `viewers()`: who may see subjects of this kind on a brand (null: a
 *   subject without a brand, a console filing). It is the recipient guard of
 *   D-ESC-09 — a stage member outside it is skipped and recorded — and the
 *   rule for who may acknowledge (D-NTF-04). The chains page asks it per
 *   brand to warn about members who could not see a notice there.
 * - `hasReaction()`: whether the subject has a reaction of its own (Support:
 *   seen, assigned, a staff reply, a state change). Return false when the
 *   module has none; acknowledgement is Messaging's own, always counts and is
 *   not asked here.
 * - `payload()`: the payload a stage notice carries, built when the stage
 *   fires; null sends the payload the notice was raised with.
 *
 * Called inside the stage's transaction with the notice row locked: keep it
 * to reads, and throw to roll the stage back (the tick retries it).
 */
interface NoticeSubject
{
    /**
     * @return list<string>
     */
    public function viewers(string $operatorId, ?string $brandId): array;

    public function hasReaction(NoticeSubjectRef $subject): bool;

    public function payload(NoticeSubjectRef $subject): ?Data;
}
