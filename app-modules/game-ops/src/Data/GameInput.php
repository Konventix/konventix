<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Servers\ClientVersion;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The game form (design §11 "Games"), create and edit alike — the create
 * dialog sends no modes, the editor sends them all. That the icon is this
 * brand's image and that mode keys are unique is `SaveGame`'s check, because
 * both need the database.
 *
 * `clientVersion` is the client version players need (D-GOP-26, #760): null
 * is "latest", the default and a choice of its own; a text is a specific
 * version (a short label such as `26.3`). A server may override it.
 */
#[TypeScript]
final class GameInput extends Data
{
    /**
     * @param  array<int, GameModeInput>  $modes
     */
    public function __construct(
        #[Required, StringType, Max(120)]
        public readonly string $name,
        #[Required, StringType, Max(64), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly string $slug,
        #[Required]
        public readonly GameEngine $engine,
        #[DataCollectionOf(GameModeInput::class)]
        public readonly array $modes = [],
        #[Nullable, Ulid]
        public readonly ?string $iconMediaId = null,
        #[BooleanType]
        public readonly bool $isActive = true,
        #[Nullable, StringType, Max(32), Regex(ClientVersion::PATTERN)]
        public readonly ?string $clientVersion = null,
    ) {}
}
