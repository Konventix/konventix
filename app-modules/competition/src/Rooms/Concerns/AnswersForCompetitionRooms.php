<?php

declare(strict_types=1);

namespace Konventix\Competition\Rooms\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Actions\RecordResultAtDesk;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Rooms\RoomAnswerMemo;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * What both room kinds share (spec A3.2): the desk is
 * `competition.record-results`, brand-scoped like every capability; a
 * participant is a roster member of an **active** entrant (registered or
 * checked in) — read through the team at request time, so a withdrawal or a
 * roster change applies on the next request (D-CHT-03).
 *
 * **Brand-explicit, never through the ambient `BrandScope`.** Every read
 * escapes the scope and pins the subject's own `brand_id`; whether that
 * brand may be answered for at all is `reachable()`: the resolved brand on
 * a brand host, the console's `ConsoleScope` on the admin host (where no
 * brand resolves and `BrandScope` would read nothing, pre-flight A12).
 * Anything else — another brand's host, a listener without a request — is
 * a stranger and reads as "no such subject". The staff check is the
 * desk's recording capability asked of the person (`Actor::can()`, ADR-0015
 * step 4 R28), whose permissions team is then the subject's brand (brand
 * host) or the console scope's team (admin host).
 *
 * Rows and a person's side are read once per request (`RoomAnswerMemo`) for
 * the `can*()` answers; `exists()` is never remembered, so a row that
 * changed earlier in the request is seen; the reach and the capability are asked
 * on every call.
 */
trait AnswersForCompetitionRooms
{
    /**
     * May this request answer for a subject of `$brandId`? The resolved
     * brand when there is one, else the console scope.
     */
    private function reachable(string $brandId): bool
    {
        $ambient = app(BrandContext::class)->id();

        if ($ambient !== null) {
            return $ambient === $brandId;
        }

        $scope = app(ConsoleScope::class);

        return $scope->isResolved() && $scope->allows($brandId);
    }

    /**
     * The competition row, whatever its status or brand, read once per
     * request — both kinds share it.
     */
    private function competitionOf(string $competitionId): ?Competition
    {
        return $this->memo()->remember('competition:'.$competitionId, fn (): ?Competition => $this->readCompetition($competitionId));
    }

    /**
     * The competition row, read afresh — for `exists()`, which is never
     * remembered.
     */
    private function readCompetition(string $competitionId): ?Competition
    {
        return Competition::withoutBrandScope()->whereKey($competitionId)->first();
    }

    private function memo(): RoomAnswerMemo
    {
        return app(RoomAnswerMemo::class);
    }

    private function userKey(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : '';
    }

    private function isStaff(Authenticatable $user): bool
    {
        return Actor::fromPrincipal($user)->can(RecordResultAtDesk::capability());
    }

    /**
     * The teams this person is on, as a sub-select.
     *
     * @return Builder<CompetitionTeamMember>
     */
    private function teamsOf(Authenticatable $user, string $brandId): Builder
    {
        return CompetitionTeamMember::withoutBrandScope()
            ->forBrand($brandId)
            ->select('competition_team_id')
            ->where('user_id', (string) $user->getAuthIdentifier());
    }

    /**
     * @return list<string>
     */
    private function activeStates(): array
    {
        return [EntrantState::Registered->value, EntrantState::CheckedIn->value];
    }
}
