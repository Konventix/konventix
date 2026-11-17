<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Konventix\GameOps\Database\Factories\MatchSessionFactory;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * The handler-side lifecycle of one Competition match (spec §4.4). Written by
 * Actions only (`forceFill` under `lockForUpdate()`); `state` changes through
 * `SessionTransitions`. `engine` is the engine the session was set up for
 * (A3, #781): its handler comes from it, not from the game's current engine.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $competition_match_id
 * @property string $competition_id
 * @property string $event_id
 * @property string $game_id
 * @property string $game_mode_id
 * @property GameEngine $engine
 * @property MatchSessionState $state
 * @property CarbonImmutable $scheduled_at
 * @property int $best_of
 * @property list<string> $map_pool
 * @property list<array{entrant_id: string, name: string, member_user_ids: list<string>}> $sides
 * @property int $attempt
 * @property int $allocation_failures
 * @property string|null $handler_match_id
 * @property string|null $webhook_token_hash
 * @property FailureReason|null $failure_reason
 * @property string|null $failure_detail
 * @property bool $allow_missing_accounts
 * @property int $handler_misses
 * @property CarbonImmutable|null $last_handler_seen_at
 * @property CarbonImmutable|null $unhealthy_since
 * @property CarbonImmutable|null $live_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $failed_at
 * @property array{scores?: array<string, int>, winner_entrant_id?: string|null, maps?: list<array{name: string, scores: array<string, int>}>, reported_at?: string, late_reports?: list<array<string, mixed>>}|null $result
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class MatchSession extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<MatchSessionFactory> */
    use HasFactory, HasUlids;

    protected $table = 'game_ops_match_sessions';

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'state' => 'waiting',
        'attempt' => 1,
        'allocation_failures' => 0,
        'allow_missing_accounts' => false,
        'handler_misses' => 0,
    ];

    protected static function newFactory(): MatchSessionFactory
    {
        return MatchSessionFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'engine' => GameEngine::class,
            'state' => MatchSessionState::class,
            'failure_reason' => FailureReason::class,
            'scheduled_at' => 'immutable_datetime',
            'map_pool' => 'array',
            'sides' => 'array',
            'result' => 'array',
            'best_of' => 'integer',
            'attempt' => 'integer',
            'allocation_failures' => 'integer',
            'handler_misses' => 'integer',
            'allow_missing_accounts' => 'boolean',
            'last_handler_seen_at' => 'immutable_datetime',
            'unhealthy_since' => 'immutable_datetime',
            'live_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /**
     * @return BelongsTo<Game, $this>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * @return BelongsTo<GameMode, $this>
     */
    public function mode(): BelongsTo
    {
        return $this->belongsTo(GameMode::class, 'game_mode_id');
    }

    /**
     * The newest deployment that holds or awaits a server: not terminal and
     * not on its way back (`releasing`), so a retry or a manual server can
     * replace a deployment that is still being returned. Read without the
     * brand scope: jobs, listeners and the admin host all call this.
     */
    public function currentDeployment(): ?Deployment
    {
        /** @var Deployment|null */
        return Deployment::withoutBrandScope()
            ->where('match_session_id', $this->id)
            ->whereIn('state', [DeploymentState::Requested, DeploymentState::Allocating, DeploymentState::Ready, DeploymentState::InUse])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Not ended and not cancelled: a session that still holds a match, a
     * failed one included (the desk may still attach or retry it).
     *
     * @param  Builder<MatchSession>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNotIn('state', array_map(
            static fn (MatchSessionState $state): string => $state->value,
            array_filter(MatchSessionState::cases(), static fn (MatchSessionState $state): bool => $state->isTerminal()),
        ));
    }

    /**
     * Sessions whose snapshot lists the user on either side (GDPR export and
     * erasure). A ULID has no characters JSON or LIKE would treat specially,
     * so the text match on the quoted id is exact; anything else matches
     * nothing.
     *
     * @param  Builder<MatchSession>  $query
     */
    public function scopeHavingMember(Builder $query, string $userId): void
    {
        if (preg_match('/^[0-9A-Za-z]{26}$/', $userId) !== 1) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereRaw('sides::text like ?', ['%"'.$userId.'"%']);
    }

    /**
     * Every roster member of both sides, once.
     *
     * @return list<string>
     */
    public function memberUserIds(): array
    {
        return array_values(array_unique(array_merge(...array_map(
            static fn (array $side): array => Arr::get($side, 'member_user_ids') ?? [],
            $this->sides,
        ))));
    }
}
