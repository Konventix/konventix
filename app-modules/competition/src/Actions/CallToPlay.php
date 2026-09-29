<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Board\Estimation\RoundShape;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\PlayCall;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * "Ask them to play" (board design §7.4, §8.5): a notice to every roster
 * member of every side of every match in scope that is not being played yet
 * (ruling 19), one per user, through Messaging's published API after commit
 * and only with `competition` on (`NotifiesRosterMembers`). Scope is a round
 * (`"<bracket>|<round>"`) or the whole block (null). Refused within 15
 * minutes of the last call of the same scope. `ManageSchedule`.
 *
 * @return int how many people were addressed
 */
final class CallToPlay
{
    use GuardsCompetitionLifecycle;
    use NotifiesRosterMembers;

    public const int WINDOW_MINUTES = 15;

    public function handle(Stage $stage, ?string $roundKey, ?string $issuedBy): int
    {
        [$bracket, $round] = $roundKey === null ? [null, null] : $this->parse($roundKey);

        return DB::transaction(function () use ($stage, $roundKey, $bracket, $round, $issuedBy): int {
            $this->guardStillBeingPlayed($stage->competition_id);
            Stage::withoutBrandScope()->whereKey($stage->id)->lockForUpdate()->firstOrFail();

            $last = PlayCall::withoutBrandScope()
                ->where('stage_id', $stage->id)
                ->where(fn ($query) => $round === null
                    ? $query->whereNull('round')
                    : $query->where('round', $round)->where('bracket', $bracket))
                ->latest('issued_at')
                ->first();

            if ($last !== null && $last->issued_at->greaterThan(now()->subMinutes(self::WINDOW_MINUTES))) {
                $left = (int) ceil(self::WINDOW_MINUTES - ($last->issued_at->diffInSeconds(now(), true) / 60));

                throw BoardWriteRefusedException::calledTooRecently($stage->id, max(1, $left));
            }

            /** @var Competition $competition */
            $competition = Competition::withoutBrandScope()->where('brand_id', $stage->brand_id)->findOrFail($stage->competition_id);

            $matches = CompetitionMatch::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->where('stage_id', $stage->id)
                ->whereIn('state', [MatchState::Pending->value, MatchState::Scheduled->value])
                ->get()
                ->filter(fn (CompetitionMatch $match): bool => $roundKey === null || RoundShape::keyFor($match->bracket, $match->round) === $roundKey);

            $slots = MatchSlot::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->whereIn('competition_match_id', $matches->pluck('id'))
                ->whereNotNull('entrant_id')
                ->orderBy('position')
                ->get()
                ->groupBy('competition_match_id');

            $entrants = Entrant::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->whereIn('id', $slots->flatten()->pluck('entrant_id'))
                ->get()
                ->keyBy('id');
            $teams = CompetitionTeam::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->whereIn('id', $entrants->pluck('competition_team_id'))
                ->pluck('name', 'id');
            $addressed = [];

            foreach ($matches as $match) {
                $sides = ($slots->get($match->id) ?? collect())->pluck('entrant_id')->map(strval(...))->values()->all();

                if (count($sides) !== 2) {
                    continue;
                }

                foreach ($sides as $index => $entrantId) {
                    $entrant = $entrants->get($entrantId);
                    $opponent = $entrants->get($sides[1 - $index]);
                    $userIds = $entrant?->memberUserIds() ?? [];

                    $this->notifyRosterAfterCommit($userIds, $stage->brand_id, 'competition.call-to-play', new EntrantNoticeData(
                        competitionName: $competition->name,
                        teamName: (string) ($teams[$entrant?->competition_team_id] ?? '—'),
                        detail: '',
                        roundLabel: __('Round :round', ['round' => (string) $match->round]),
                        opponentName: (string) ($teams[$opponent?->competition_team_id] ?? '—'),
                    ));

                    array_push($addressed, ...$userIds);
                }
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
}
