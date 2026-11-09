<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\ClientVersionMode;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Servers\ClientVersion;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The catalogue-server form (spec B12), create and edit alike. Host rules
 * are the manual server's (`ManualServerInput`). The secrets are write-only:
 * a blank one keeps the stored value (`SaveStaticServer`, the connections'
 * rule), `clearRconPassword` / `clearServerPassword` drop one on purpose.
 * That `gameId` is a game of this brand and that the name is free is the
 * Action's check, because both need the database.
 *
 * `kind` (D-GOP-18, #760) is CS2 for a new server that names none, which is
 * what every server was before it existed. On an update, `kind`, `rconPort`,
 * `isVisible` and `eventIds` left out (null) keep what the server has, so an
 * API client written before them cannot flip a Minecraft server to CS2 or
 * hide a server by saving it; `competitionId` is replaced (null clears). A Minecraft server has no TV port and no join password:
 * the Action drops both whatever is sent. `rconPort` is Minecraft's.
 * `eventIds` replaces the server's event assignments (an empty list makes it
 * console-only), `isVisible` is the "visible to players" switch and
 * `competitionId` the competition whose chat room the server will use
 * (D-GOP-22); the Action checks the events against the brand.
 *
 * `isFunServer` (D-GOP-27) is the "Server chat (fun server)" switch of a CS2
 * server, off for a new server and left as it is when null: while it is on,
 * Konventix reads the server's own chat through an HTTP log address it
 * registers over RCON and the server is never offered to the tournament desk.
 * It needs an RCON password and a server no match holds; only CS2 has it.
 *
 * The client version players need (D-GOP-26): `clientVersionMode` is `game`
 * (like the server's game, the default for a new server), `latest` or
 * `specific`; `clientVersion` is the text and counts only for `specific`,
 * which needs it. A mode left out (null) on an update keeps what the server
 * has, like `kind`.
 */
#[TypeScript]
final class StaticServerInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(80)]
        public readonly string $name,
        #[Required, Max(253), Regex('/^[A-Za-z0-9][A-Za-z0-9.-]*$/')]
        public readonly string $host,
        #[Required, IntegerType, Between(1, 65535)]
        public readonly int $port,
        #[Nullable, Ulid]
        public readonly ?string $gameId = null,
        #[Nullable, IntegerType, Between(1, 65535)]
        public readonly ?int $tvPort = null,
        #[Nullable, Max(255)]
        public readonly ?string $rconPassword = null,
        #[Nullable, Max(255)]
        public readonly ?string $serverPassword = null,
        #[BooleanType]
        public readonly bool $clearRconPassword = false,
        #[BooleanType]
        public readonly bool $clearServerPassword = false,
        #[Nullable, StringType, Max(500)]
        public readonly ?string $notes = null,
        #[Nullable]
        public readonly ?ServerKind $kind = null,
        #[Nullable, IntegerType, Between(1, 65535)]
        public readonly ?int $rconPort = null,
        #[Nullable, BooleanType]
        public readonly ?bool $isVisible = null,
        #[Nullable, Ulid]
        public readonly ?string $competitionId = null,
        /** @var list<string>|null */
        #[Nullable, ArrayType, Max(50)]
        public readonly ?array $eventIds = null,
        #[Nullable]
        public readonly ?ClientVersionMode $clientVersionMode = null,
        #[Nullable, StringType, Max(32), Regex(ClientVersion::PATTERN)]
        public readonly ?string $clientVersion = null,
        #[Nullable, BooleanType]
        public readonly ?bool $isFunServer = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['eventIds.*' => ['ulid']];
    }
}
