<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Board\Estimation\RoundShape;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\PlayCall;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * "Ask them to play" (board design §7.4, §8.5): a notice to every roster
 * member of a side of a match not being played yet (ruling 19), through
 * Messaging's published API after commit and only with `competition` on
 * (`NotifiesRosterMembers`). Scope is a round (`"<bracket>|<round>"`) or the
 * whole block (null). Refused within 15 minutes of the last call of the same
 * scope. `ManageSchedule`.
 *
 * **One notice per person per call** (ruling P9, board design §14, final
 * review I2). A round scope already holds at most one open match per
 * entrant. The whole-block scope used to notify a person once per open match
 * — every round of a round-robin or group stage at once — so it now
 * addresses each entrant about their own single *earliest* open match with
 * both sides known: lowest round first, then earliest `scheduled_at`. Two
 * entrants paired against each other can therefore be told about different
 * matches when one of them still has an earlier one open elsewhere; nobody
 * is ever told about more than their own earliest.
 *
 * @return int how many people were addressed
 */
final class CallToPlay implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;
    use NotifiesRosterMembers;

    public const int WINDOW_MINUTES = 15;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(Stage $stage, ?string $roundKey, ?string $issuedBy): int
    {
        [$bracket, $round] = $roundKey === null ? [null, null] : $this->parse($roundKey);

        return DB::transaction(function () use ($stage, $roundKey, $bracket, $round, $issuedBy): int {
            $this->guardStillBeingPlayed($stage->competition_id);
            Stage::withoutBrandScope()->where('brand_id', $stage->brand_id)->whereKey($stage->id)->lockForUpdate()->firstOrFail();

            $last = PlayCall::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->where('stage_id', $stage->id)
                ->where(fn ($query) => $round === null
                    ? $query->whereNull('round')
                    : $query->where('round', $round)->where('bracket', $bracket))
                ->latest('issued_at')
                ->first();

            if ($last !== null && $last->issued_at->greaterThan(now()->subMinutes(self::WINDOW_MINUTES))) {
                $left = (int) ceil(self::WINDOW_MINUTES - ($last->issued_at->diffInSeconds(now(), true) / 60));

                throw BoardWriteRefusedException::calledTooRecently(max(1, $left));
            }

            /** @var Competition $competition */
            $competition = Competition::withoutBrandScope()->where('brand_id', $stage->brand_id)->findOrFail($stage->competition_id);

            $openMatches = CompetitionMatch::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->where('stage_id', $stage->id)
                ->whereIn('state', [MatchState::Pending->value, MatchState::Scheduled->value])
                ->get()
                ->filter(fn (CompetitionMatch $match): bool => $roundKey === null || RoundShape::keyFor($match->bracket, $match->round) === $roundKey);

            $slots = MatchSlot::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->whereIn('competition_match_id', $openMatches->pluck('id'))
                ->whereNotNull('entrant_id')
                ->orderBy('position')
                ->get()
                ->groupBy('competition_match_id');

            $bothSidesKnown = $openMatches->filter(fn (CompetitionMatch $match): bool => ($slots->get($match->id) ?? collect())->count() === 2);

            // Ruling P9: earliest open match first, then earliest scheduled,
            // then the id for a deterministic tie-break — the first match
            // that claims an entrant here is the only one that ever
            // addresses them.
            $ordered = $bothSidesKnown->values()->all();
            usort($ordered, static fn (CompetitionMatch $a, CompetitionMatch $b): int => [$a->round, $a->scheduled_at?->getTimestamp() ?? PHP_INT_MAX, $a->id]
                <=> [$b->round, $b->scheduled_at?->getTimestamp() ?? PHP_INT_MAX, $b->id]);

            /** @var array<string, CompetitionMatch> $earliestMatchByEntrant */
            $earliestMatchByEntrant = [];

            foreach ($ordered as $match) {
                foreach (($slots->get($match->id) ?? collect())->pluck('entrant_id')->map(strval(...)) as $entrantId) {
                    $earliestMatchByEntrant[$entrantId] ??= $match;
                }
            }

            $entrants = Entrant::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->whereIn('id', array_keys($earliestMatchByEntrant))
                ->get()
                ->keyBy('id');
            $teams = CompetitionTeam::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->whereIn('id', $entrants->pluck('competition_team_id'))
                ->pluck('name', 'id');
            $addressed = [];

            foreach ($earliestMatchByEntrant as $entrantId => $match) {
                $sides = ($slots->get($match->id) ?? collect())->pluck('entrant_id')->map(strval(...))->values()->all();
                $opponentId = $sides[0] === $entrantId ? ($sides[1] ?? null) : $sides[0];

                $entrant = $entrants->get($entrantId);
                $opponent = $entrants->get($opponentId);
                $userIds = $entrant?->memberUserIds() ?? [];
                [$bracketLabel, $bracketLabelParams] = $this->bracketLabelFor($match->bracket);

                $this->notifyRosterAfterCommit($userIds, $stage->brand_id, 'competition.call-to-play', new EntrantNoticeData(
                    competitionName: $competition->name,
                    teamName: (string) ($teams[$entrant?->competition_team_id] ?? '—'),
                    detail: '',
                    bracketLabel: $bracketLabel,
                    bracketLabelParams: $bracketLabelParams,
                    roundLabel: 'Round :round',
                    roundLabelParams: ['round' => (string) $match->round],
                    opponentName: (string) ($teams[$opponent?->competition_team_id] ?? '—'),
                    url: $this->matchUrl($stage->brand_id, $competition, $match->id),
                ));

                array_push($addressed, ...$userIds);
            }

            // A call that reached nobody — no open match with both sides
            // known, or rosters nobody is on — is not a call (#375): it
            // neither counts in `competition_calls_to_play_total` nor starts
            // the 15-minute window, so the desk can press again the moment
            // there is somebody to ask. The counter increment below sits
            // beside the `PlayCall` write and is skipped by the same return.
            if ($addressed === []) {
                return 0;
            }

            $call = new PlayCall(['stage_id' => $stage->id, 'bracket' => $bracket, 'round' => $round, 'issued_by' => $issuedBy, 'issued_at' => now()]);
            $call->forceFill(['brand_id' => $stage->brand_id])->save();

            $brandId = $stage->brand_id;

            DB::afterCommit(static function () use ($brandId): void {
                app(Metrics::class)->increment('competition_calls_to_play_total', ['brand' => BrandSlugs::of($brandId)]);
            });

            return count(array_unique($addressed));
        });
    }

    /**
     * @return array{0: string|null, 1: int}
     */
    private function parse(string $roundKey): array
    {
        [$bracket, $round] = explode('|', $roundKey, 2) + [null, '0'];

        return [$bracket === '' ? null : $bracket, (int) $round];
    }

    /**
     * The English catalog key for a match's bracket, and the placeholders it
     * needs — the same vocabulary `matchLabel.ts`'s `bracketLabel()` uses on
     * the console side, so the two read the same. `null` for every
     * one-bracket format (single elimination, round robin, swiss, a
     * leaderboard).
     *
     * @return array{0: string|null, 1: array<string, string>}
     */
    private function bracketLabelFor(?string $bracket): array
    {
        return match (true) {
            $bracket === null => [null, []],
            $bracket === 'winners' => ['Winners', []],
            $bracket === 'losers' => ['Losers', []],
            $bracket === 'grand_final' => ['Grand final', []],
            str_starts_with($bracket, 'group-') => ['Group :name', ['name' => substr($bracket, 6)]],
            default => [$bracket, []],
        };
    }
}
