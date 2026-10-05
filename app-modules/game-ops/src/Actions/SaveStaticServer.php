<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Data\StaticServerInput;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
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
 * The row is locked for the read-merge-write. The brand comes from the
 * caller, not from context: the admin host resolves none (ADR-0029).
 */
final class SaveStaticServer implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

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

            /** @var StaticServer $row */
            $row = $server === null
                ? new StaticServer
                : StaticServer::withoutBrandScope()->lockForUpdate()->findOrFail($server->getKey());

            $stored = $row->secrets ?? [];
            $secrets = $stored;
            $endpointMoved = $row->exists && (mb_strtolower($row->host) !== mb_strtolower($input->host) || $row->port !== $input->port);

            foreach ([
                'rcon_password' => [$input->rconPassword, $input->clearRconPassword],
                'server_password' => [$input->serverPassword, $input->clearServerPassword],
            ] as $key => [$typed, $clear]) {
                if (is_string($typed) && trim($typed) !== '') {
                    $secrets[$key] = $typed;
                } elseif ($clear || $endpointMoved) {
                    unset($secrets[$key]);
                }
            }

            $row->forceFill([
                'brand_id' => $brandId,
                'game_id' => $input->gameId,
                'name' => $input->name,
                'host' => $input->host,
                'port' => $input->port,
                'tv_port' => $input->tvPort,
                'secrets' => $secrets === [] ? null : $secrets,
                'notes' => $input->notes !== null && trim($input->notes) !== '' ? $input->notes : null,
                ...($row->exists ? [] : ['is_enabled' => true]),
            ])->save();

            return $row;
        });
    }

    private function guardName(string $brandId, string $name, mixed $exceptId): void
    {
        $taken = StaticServer::withoutBrandScope()
            ->forBrand($brandId)
            ->where('name', $name)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'name' => __('This brand already has a server with that name.'),
            ]);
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
