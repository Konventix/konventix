<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A module's answer for one kind of room subject (ADR-0078, D-CHT-01).
 * Community owns rooms and asks; the subject's module answers from its own
 * tables. `exists()` and `describe()` may run without a resolved brand (a
 * listener, the sweep, the console), so they escape `BrandScope` and read by
 * id; the `can*()` and `roleOf()` answers run on the brand host for the
 * resolved brand and must refuse a subject of another brand. `canWrite()`
 * includes the subject's state (a finished match is read-only). Every
 * refusal a viewer can observe is a 404.
 */
interface RoomSubjectType
{
    public function module(): string;

    public function kind(): RoomSubjectKind;

    public function exists(string $subjectId): bool;

    public function describe(string $subjectId): RoomSubjectDescription;

    /**
     * The brand the subject belongs to, or null when there is no such
     * subject — what `describe()->brandId` says, without the title and url
     * (one cheap read for the callers that only need the brand: heartbeat,
     * read, post). Like `describe()` it may run without a resolved brand.
     */
    public function brandOf(string $subjectId): ?string;

    public function canRead(Authenticatable $user, string $subjectId): bool;

    public function canWrite(Authenticatable $user, string $subjectId): bool;

    public function canModerate(Authenticatable $user, string $subjectId): bool;

    /** 'side_a' | 'side_b' | 'staff' | null — a display label, never a permission. */
    public function roleOf(Authenticatable $user, string $subjectId): ?string;

    /**
     * `roleOf()` for several people at once, one read for the subject instead
     * of one per person: the labels by user id, people without a label left out.
     *
     * @param  list<Authenticatable>  $users
     * @return array<string, string>
     */
    public function rolesOf(array $users, string $subjectId): array;
}
