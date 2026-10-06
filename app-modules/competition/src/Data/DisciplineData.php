<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\LinkedProvider;
use Konventix\Competition\Models\Discipline;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The discipline form of the console (design §9): one source of validation,
 * props and TypeScript (ADR-0009).
 *
 * `Discipline` is the source of record for contest defaults (ADR-0062,
 * D-GOP-04 amended) — team size, duration hint and draws live here, for
 * every kind, so no consumer needs a null-game fallback chain. `gameId` is
 * the module's single GameOps reference: a plain ULID with no FK
 * (ADR-0014), null for every kind that is not a video game. The editor
 * picks it from `competition_game_catalogue`, Competition's projection of
 * GameOps' `GameCatalogued` (ADR-0062); a hand-typed id from before the
 * picker stays valid. `gameMode` is one of that game's mode keys and
 * `mapPool` the maps its veto runs over (GameOps design §9.1, D-GOP-08);
 * that the mode belongs to the game is `GuardsDisciplineGame`'s check,
 * because it needs the catalogue.
 *
 * `requiresLinkedProvider` is the linked-account signup rule (design §5.6):
 * null for none, otherwise the provider everyone entering or joining a team
 * must have linked. The enum keeps the console's select and the validation
 * to the providers Competition knows.
 *
 * Uniqueness of the slug per brand is the table's index and the Action's
 * job, not a rule here.
 */
#[TypeScript]
final class DisciplineData extends Data
{
    public function __construct(
        #[Required]
        public readonly DisciplineKind $kind,

        #[Required, StringType, Max(255)]
        public readonly string $name,

        #[Required, StringType, Max(255), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly string $slug,

        #[Required, IntegerType, Min(1), Max(64)]
        public readonly int $teamSize,

        #[Required, IntegerType, Min(1), Max(1440)]
        public readonly int $avgMatchMinutes,

        #[Required, BooleanType]
        public readonly bool $allowDraws,

        #[Nullable, Ulid]
        public readonly ?string $gameId = null,

        #[Nullable]
        public readonly ?LinkedProvider $requiresLinkedProvider = null,

        #[Nullable, StringType, Max(64), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly ?string $gameMode = null,

        /** @var list<string>|null */
        #[Nullable, ArrayType, Max(50)]
        public readonly ?array $mapPool = null,

        /** Spec A8: what a game-server result does in this discipline's competitions. */
        public readonly GameServerResultMode $gameServerResults = GameServerResultMode::Automatic,
    ) {}

    /**
     * Each map as TMT2 names it: a map name, or a workshop id with a label
     * after a slash (`3070923343/fy_pool_day`).
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'mapPool.*' => ['string', 'regex:/^[A-Za-z0-9_.\/-]{1,64}$/'],
        ];
    }

    public static function fromModel(Discipline $discipline): self
    {
        return new self(
            kind: $discipline->kind,
            name: $discipline->name,
            slug: $discipline->slug,
            teamSize: $discipline->team_size,
            avgMatchMinutes: $discipline->avg_match_minutes,
            allowDraws: $discipline->allow_draws,
            gameId: $discipline->game_id,
            requiresLinkedProvider: $discipline->requires_linked_provider,
            gameMode: $discipline->game_mode,
            mapPool: $discipline->map_pool,
            gameServerResults: $discipline->game_server_results,
        );
    }
}
