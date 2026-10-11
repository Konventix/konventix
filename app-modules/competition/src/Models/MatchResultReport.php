<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * What one side of a match says the result was (design §8.2).
 *
 * A claim, not a result. Two agreeing claims make a result and the match is
 * recorded; two disagreeing claims make a dispute and **both rows stay**, so
 * the desk resolving it can see what each side actually said rather than
 * whichever one was written last.
 *
 * `scores` is keyed by **slot position**. A correction re-routes entrants
 * through the progression graph (§8.5), so the entrant behind slot 2 can
 * change over the life of a match while the slot cannot; positions also make
 * "do these two reports agree?" a plain comparison of two maps with the same
 * keys. The entrant-keyed form `RecordMatchResult` wants is resolved from the
 * match's slots at the moment of recording.
 *
 * `reported_by_user_id` and `proof_media_id` are bare ULIDs: Identity owns
 * users and Platform owns the media library (ADR-0014, ADR-0035).
 *
 * The datetimes are annotated `CarbonInterface`, not `Carbon`:
 * `Date::use(CarbonImmutable::class)` is app-wide and `CarbonImmutable` does
 * not extend `Illuminate\Support\Carbon` (#312).
 *
 * Since 0.21.0 (spec A8) a row may also be the game server's result
 * (`source = game_server`, no entrant, no person): it waits for both sides'
 * confirmation or the desk, and every reader of the sides' claims ignores it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $competition_match_id
 * @property string|null $entrant_id null for a game-server report
 * @property string|null $reported_by_user_id null once the reporter was erased (GDPR)
 * @property array<int|string, int|null> $scores
 * @property string|null $proof_media_id
 * @property ReportSource $source
 * @property array<int|string, mixed>|null $confirmed_positions slot position => the entrant ULID that confirmed a game-server report from it (json; read through confirmedPositions())
 * @property string|null $winner_entrant_id the winner a game-server report named (null: none named, or a report filed before 0.23.5)
 * @property CarbonInterface|null $escalated_at when a game-server report went to the desk
 * @property CarbonInterface|null $superseded_at when a side's own report replaced a game-server report; kept as dispute evidence, never pending again
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class MatchResultReport extends Model
{
    use BelongsToBrand;
    use HasUlids;

    /**
     * A row is a side's claim unless the game server filed it (spec A8): the
     * model says so too, not only the column default, so a freshly built
     * report reads its source before it is refreshed.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'source' => 'participant',
    ];

    protected $fillable = [
        'competition_match_id', 'entrant_id', 'reported_by_user_id', 'scores', 'proof_media_id',
        'source', 'confirmed_positions', 'escalated_at', 'superseded_at', 'winner_entrant_id',
    ];

    /**
     * The claim as `position => score`, positions as integers and in
     * ascending order.
     *
     * A json column hands its keys back as strings, and two reports that
     * disagree only about the type of their keys agree about the result.
     * Normalising here, once, is what lets {@see agreesWith()} be `===`.
     *
     * @return array<int, int|null>
     */
    public function normalisedScores(): array
    {
        $scores = [];

        foreach ($this->scores as $position => $score) {
            $scores[(int) $position] = $score === null ? null : (int) $score;
        }

        ksort($scores);

        return $scores;
    }

    /**
     * Whether the two sides said the same thing (§8.2): identical scores for
     * identical positions.
     */
    public function agreesWith(self $other): bool
    {
        return $this->normalisedScores() === $other->normalisedScores();
    }

    public function isFromGameServer(): bool
    {
        return $this->source === ReportSource::GameServer;
    }

    /**
     * The slot positions whose side confirmed a game-server report, as
     * integers, ascending. Given the match's sides now (`position => entrant
     * ULID`), only the confirmations still standing count: one given by a
     * team a correction has since moved out of the slot does not.
     *
     * @param  array<int, string>|null  $sidesByPosition
     * @return list<int>
     */
    public function confirmedPositions(?array $sidesByPosition = null): array
    {
        $confirmations = $sidesByPosition === null
            ? $this->confirmations()
            : $this->standingConfirmations($sidesByPosition);

        return array_keys($confirmations);
    }

    /**
     * The confirmations given by the team that stands in the slot now,
     * `position => entrant ULID`, ascending by position.
     *
     * @param  array<int, string>  $sidesByPosition
     * @return array<int, string>
     */
    public function standingConfirmations(array $sidesByPosition): array
    {
        return array_filter(
            $this->confirmations(),
            static fn (string $entrantId, int $position): bool => ($sidesByPosition[$position] ?? null) === $entrantId,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Every recorded confirmation, `position => entrant ULID`, ascending.
     *
     * @return array<int, string>
     */
    private function confirmations(): array
    {
        $confirmations = [];

        foreach ($this->confirmed_positions ?? [] as $position => $entrantId) {
            if (is_string($entrantId)) {
                $confirmations[(int) $position] = $entrantId;
            }
        }

        ksort($confirmations);

        return $confirmations;
    }

    /**
     * @return BelongsTo<CompetitionMatch, $this>
     */
    public function match(): BelongsTo
    {
        return $this->belongsTo(CompetitionMatch::class, 'competition_match_id');
    }

    /**
     * @return BelongsTo<Entrant, $this>
     */
    public function entrant(): BelongsTo
    {
        return $this->belongsTo(Entrant::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scores' => 'array',
            'source' => ReportSource::class,
            'confirmed_positions' => 'array',
            'escalated_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }
}
