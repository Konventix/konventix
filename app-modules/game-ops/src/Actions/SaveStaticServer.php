<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Chat\Cs2LogSecret;
use Konventix\GameOps\Data\StaticServerInput;
use Konventix\GameOps\Enums\ClientVersionMode;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Jobs\SyncCs2LogAddress;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Models\StaticServerEvent;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Operators\ConsoleEventSources;
use LogicException;

/**
 * Creates or updates a catalogue server (spec B12). The secrets are
 * write-only, `SaveConnection`'s rule: a blank field keeps the stored value
 * (the console never had it to send back), `clear*` drops one, a typed one
 * replaces it. A stored secret belongs to the endpoint it was entered for:
 * when the host or the port changes, a blank secret field clears it instead
 * of keeping it, so a servers manager cannot repoint an entry at a host of
 * their own and have the stored RCON password sent there.
 *
 * A Minecraft server's RCON runs on its own `rcon_port` (#763), so its RCON
 * password is dropped only when the host or the RCON port changes, not when
 * the game port does; the join password and CS2 (RCON on the game port) keep
 * the rule above. The returned row says which secrets went because the
 * address moved (`StaticServer::$secretsDropped`) so the console can tell
 * the person to enter them again.
 *
 * The kind (#760, D-GOP-18) shapes what is stored: a Minecraft server keeps
 * no TV port and no join password (a stored one is dropped) and gets an RCON
 * port; a CS2 server keeps no RCON port. A server a match holds cannot
 * change kind. `eventIds` replaces the event assignments (D-GOP-19) and each
 * must be an event of the brand. The RCON port counts as part of the
 * endpoint a stored password belongs to.
 *
 * The fun-server switch (D-GOP-27, #760) is CS2's: on, the server needs an
 * RCON password (Konventix registers its log address over it) and must not be
 * held by a match, gets a log secret (kept encrypted, its hash is what the
 * webhook compares) and `SyncCs2LogAddress` registers the address after the
 * commit; off (or another kind, or the endpoint moved), the secret is dropped
 * and the job removes the address that was registered, and only it. A save
 * that leaves the switch out keeps it.
 *
 * The client version players need (D-GOP-26): a new server is "like its
 * game"; `specific` needs a version and any other mode drops the stored text.
 * A mode left out on an update keeps the stored one. A Minecraft server may
 * name a game too, which is where "like the game" reads from.
 *
 * Audited as `game-ops.server-created` / `game-ops.server-updated` (#751): name,
 * address and, per secret, only whether it is set afterwards, never its value.
 * Database only, so a dry run is honest.
 *
 * The row is locked for the read-merge-write. The brand comes from the
 * caller, not from context: the admin host resolves none (ADR-0029).
 */
final class SaveStaticServer implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    /** The unique index on (brand_id, name). */
    private const string NAME_INDEX = 'game_ops_static_servers_brand_id_name_unique';

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(string $brandId, StaticServerInput $input, ?StaticServer $server = null): StaticServer
    {
        if ($server !== null && $server->brand_id !== $brandId) {
            throw new LogicException('A server is saved under its own brand.');
        }

        return DB::transaction(function () use ($brandId, $input, $server): StaticServer {
            $this->guardName($brandId, $input->name, $server?->getKey());
            $this->guardGame($brandId, $input->gameId);
            $eventIds = $input->eventIds === null ? null : $this->guardEvents($brandId, $input->eventIds);

            /** @var StaticServer $row */
            $row = $server === null
                ? new StaticServer
                : StaticServer::withoutBrandScope()->lockForUpdate()->findOrFail($server->getKey());

            $created = ! $row->exists;
            $stored = $row->secrets ?? [];
            $secrets = $stored;
            $kind = $input->kind ?? ($row->exists ? $row->kind : ServerKind::Cs2);
            $minecraft = $kind === ServerKind::MinecraftJava;
            [$versionMode, $version] = $this->clientVersion($input, $row);
            $versionBefore = $row->exists ? ['client_version_mode_before' => $row->client_version_mode->value, 'client_version_before' => $row->client_version] : [];
            $rconPort = $minecraft ? ($input->rconPort ?? $row->rcon_port ?? ServerKind::MINECRAFT_DEFAULT_RCON_PORT) : null;

            if ($row->exists && $row->kind !== $kind) {
                $this->guardKindChange($row);
            }

            if ($input->isFunServer === true && $kind !== ServerKind::Cs2) {
                throw ValidationException::withMessages(['isFunServer' => __('Only a CS2 server can be a fun server.')]);
            }

            $funBefore = $row->exists && $row->is_fun_server;
            $fun = $kind === ServerKind::Cs2 && ($input->isFunServer ?? $funBefore);
            $oldLogUrl = $funBefore && $row->chat_log_secret !== null ? Cs2LogSecret::url((string) $row->getKey(), $row->chat_log_secret) : null;

            $hostMoved = $row->exists && mb_strtolower($row->host) !== mb_strtolower($input->host);
            $endpointMoved = $row->exists && (
                $hostMoved
                || $row->port !== $input->port
                || $row->rcon_port !== $rconPort
            );
            // A Minecraft server's RCON runs on its own port (#763): the
            // game port is not the address its RCON password was entered
            // for. CS2 has RCON on the game port, so it keeps the full rule.
            $rconMoved = $minecraft
                ? $hostMoved || ($row->exists && $row->rcon_port !== $rconPort)
                : $endpointMoved;

            $dropped = [];

            foreach ([
                'rcon_password' => [$input->rconPassword, $input->clearRconPassword, $rconMoved],
                'server_password' => [$minecraft ? null : $input->serverPassword, $input->clearServerPassword || $minecraft, $endpointMoved],
            ] as $key => [$typed, $clear, $moved]) {
                if (is_string($typed) && trim($typed) !== '') {
                    $secrets[$key] = $typed;
                } elseif ($clear || $moved) {
                    // Only a secret that went because the address moved is
                    // worth telling the person about: they cleared the other
                    // kind themselves.
                    if (! $clear && isset($secrets[$key])) {
                        $dropped[] = $key;
                    }

                    unset($secrets[$key]);
                }
            }

            $funChange = $fun !== $funBefore;
            $funMoved = $fun && $funBefore && $endpointMoved;
            $log = $this->logFields($row, $fun, $funBefore, $funMoved, $secrets);

            $row->forceFill([
                ...$log,
                'is_fun_server' => $fun,
                'brand_id' => $brandId,
                'game_id' => $input->gameId,
                'name' => $input->name,
                'kind' => $kind,
                'host' => $input->host,
                'port' => $input->port,
                'tv_port' => $minecraft ? null : $input->tvPort,
                'rcon_port' => $rconPort,
                'is_visible' => $input->isVisible ?? ($row->exists ? $row->is_visible : false),
                'competition_id' => $input->competitionId,
                'client_version_mode' => $versionMode,
                'client_version' => $version,
                'secrets' => $secrets === [] ? null : $secrets,
                'notes' => $input->notes !== null && trim($input->notes) !== '' ? $input->notes : null,
                ...($row->exists ? [] : ['is_enabled' => true]),
            ]);

            try {
                $row->save();
            } catch (UniqueConstraintViolationException $violation) {
                // A concurrent save took the name between `guardName` and the
                // write: the unique index answers, and the person is told the
                // same thing the pre-check would have.
                throw self::isNameCollision($violation) ? self::nameTaken() : $violation;
            }

            if ($eventIds !== null) {
                $this->syncEvents($row, $brandId, $eventIds);
            }

            // The address is registered (or taken off) after the commit, over
            // RCON: never inside this transaction, never in a dry run.
            if ($funChange || $funMoved) {
                SyncCs2LogAddress::dispatch((string) $row->getKey(), $fun ? null : $oldLogUrl)->afterCommit();
            }

            AfterCommit::dispatch(new GameOpsActionRecorded($created ? 'game-ops.server-created' : 'game-ops.server-updated', (string) $row->getKey(), $brandId, [
                'name' => $row->name,
                'kind' => $row->kind->value,
                'fun_server' => $row->is_fun_server,
                'visible' => $row->is_visible,
                'client_version_mode' => $row->client_version_mode->value,
                'client_version' => $row->client_version,
                ...$versionBefore,
                ...($eventIds === null ? [] : ['event_ids' => implode(',', $eventIds)]),
                'host' => $row->host,
                'port' => $row->port,
                'rcon_password_set' => isset($secrets['rcon_password']),
                'server_password_set' => isset($secrets['server_password']),
            ]));

            $row->secretsDropped = $dropped;

            return $row;
        });
    }

    /**
     * The log secret's columns for the switch (D-GOP-27): a new secret when
     * the switch goes on (after the checks that make it possible), none when
     * it goes off, and "not confirmed yet" when a fun server's address moved.
     * The checks run on every save of a fun server, because a cleared RCON
     * password would silently end the registration.
     *
     * @param  array<string, string>  $secrets  the secrets about to be stored
     * @return array<string, mixed>
     */
    private function logFields(StaticServer $row, bool $fun, bool $funBefore, bool $funMoved, array $secrets): array
    {
        if ($fun && ! isset($secrets['rcon_password'])) {
            throw ValidationException::withMessages([
                'isFunServer' => __('A fun server needs an RCON password: Konventix registers its chat log over it.'),
            ]);
        }

        if ($fun && ! $funBefore) {
            // A match holds the server: TMT2 manages it, Konventix must not.
            if ($row->exists && StaticServerUsage::busyDeployment((string) $row->getKey()) !== null) {
                throw ValidationException::withMessages([
                    'isFunServer' => __('A server that a match holds cannot become a fun server.'),
                ]);
            }

            [$secret, $hash] = Cs2LogSecret::issue();

            return ['chat_log_secret' => $secret, 'chat_token_hash' => $hash, 'chat_token_rotated_at' => now(), 'chat_log_registered_at' => null];
        }

        if (! $fun && $funBefore) {
            return ['chat_log_secret' => null, 'chat_token_hash' => null, 'chat_token_rotated_at' => null, 'chat_log_registered_at' => null];
        }

        return $funMoved ? ['chat_log_registered_at' => null] : [];
    }

    /**
     * Whether a unique violation is the (brand, name) index and not some
     * other constraint, which must stay the error it is.
     */
    public static function isNameCollision(UniqueConstraintViolationException $violation): bool
    {
        return str_contains($violation->getMessage(), self::NAME_INDEX);
    }

    private static function nameTaken(): ValidationException
    {
        return ValidationException::withMessages([
            'name' => __('This brand already has a server with that name.'),
        ]);
    }

    private function guardName(string $brandId, string $name, mixed $exceptId): void
    {
        $taken = StaticServer::withoutBrandScope()
            ->forBrand($brandId)
            ->where('name', $name)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw self::nameTaken();
        }
    }

    /**
     * Every given event must be one of the brand's, as the console's event
     * list knows it (GameOps keeps no event of its own to ask for this).
     *
     * @param  list<string>  $eventIds
     * @return list<string> the ids, deduplicated, in the order given
     */
    private function guardEvents(string $brandId, array $eventIds): array
    {
        $eventIds = array_values(array_unique($eventIds));

        if ($eventIds === []) {
            return [];
        }

        $known = array_column(array_filter(
            app(ConsoleEventSources::class)->eventsFor($brandId),
            static fn (array $event): bool => $event['brandId'] === $brandId,
        ), 'id');

        if (array_diff($eventIds, $known) !== []) {
            throw ValidationException::withMessages([
                'eventIds' => __('Choose events of this brand.'),
            ]);
        }

        return $eventIds;
    }

    /**
     * The mode and text to store (D-GOP-26): `specific` keeps a typed version
     * (or the stored one when none is sent), every other mode stores none.
     *
     * @return array{ClientVersionMode, string|null}
     */
    private function clientVersion(StaticServerInput $input, StaticServer $row): array
    {
        $mode = $input->clientVersionMode ?? ($row->exists ? $row->client_version_mode : ClientVersionMode::Game);

        if ($mode !== ClientVersionMode::Specific) {
            return [$mode, null];
        }

        $typed = $input->clientVersion === null ? '' : trim($input->clientVersion);
        $kept = $row->exists && $row->client_version_mode === ClientVersionMode::Specific ? $row->client_version : null;
        $version = $typed !== '' ? $typed : $kept;

        if ($version === null) {
            throw ValidationException::withMessages([
                'clientVersion' => __('Enter the version players need.'),
            ]);
        }

        return [$mode, $version];
    }

    /**
     * A server a match holds keeps its kind: the match was attached as a CS2
     * server, with a TV port and a join password.
     */
    private function guardKindChange(StaticServer $row): void
    {
        if (StaticServerUsage::busyDeployment((string) $row->getKey()) !== null) {
            throw ValidationException::withMessages([
                'kind' => __('A server that a match holds cannot change its kind.'),
            ]);
        }
    }

    /**
     * @param  list<string>  $eventIds
     */
    private function syncEvents(StaticServer $row, string $brandId, array $eventIds): void
    {
        $links = StaticServerEvent::withoutBrandScope()->where('static_server_id', $row->getKey());

        (clone $links)->whereNotIn('event_id', $eventIds)->delete();

        $have = (clone $links)->pluck('event_id')->all();

        foreach (array_diff($eventIds, $have) as $eventId) {
            (new StaticServerEvent)->forceFill([
                'brand_id' => $brandId,
                'static_server_id' => $row->getKey(),
                'event_id' => $eventId,
            ])->save();
        }
    }

    private function guardGame(string $brandId, ?string $gameId): void
    {
        if ($gameId === null) {
            return;
        }

        $exists = Game::withoutBrandScope()->forBrand($brandId)->whereKey($gameId)->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'gameId' => __('Choose a game of this brand.'),
            ]);
        }
    }
}
