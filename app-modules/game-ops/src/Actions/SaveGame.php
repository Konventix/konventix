<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Catalogue\CatalogueAnnouncement;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\GameModeInput;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\Provisioning;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Media\MediaLibrary;
use LogicException;

/**
 * Creates or updates a game and syncs its modes (design §4.1), then tells
 * Competition (`GameCatalogued`, or `GameRetired` for an inactive game).
 *
 * Modes are synced, not appended: a mode the form sends with its `id` is
 * updated, one without an id is created, and a saved mode the form left out
 * is deleted. A saved mode's `key` never changes — disciplines store it, and
 * a renamed key would silently orphan every discipline that picked it.
 *
 * Dry-run safe (#686): every effect outside the database follows the commit
 * (the announcement and the audit entry, `game-ops.game-created` or
 * `game-ops.game-updated`), so a rolled-back call tells and records nothing.
 *
 * `clientVersion` (D-GOP-26) is the client version players need: blank is
 * "latest", stored as null. The audit entry carries the new and, on an update,
 * the previous value.
 *
 * The brand comes from the caller, not from context: the admin host
 * resolves none (ADR-0029), so `brand_id` is force-filled before the save.
 */
final class SaveGame implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public function __construct(
        private readonly MediaLibrary $media,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCatalogue;
    }

    public function handle(string $brandId, GameInput $input, ?Game $game = null): Game
    {
        if ($game !== null && $game->brand_id !== $brandId) {
            throw new LogicException('A game is saved under its own brand.');
        }

        return DB::transaction(function () use ($brandId, $input, $game): Game {
            $this->guardSlug($brandId, $input->slug, $game?->getKey());
            $this->guardIcon($brandId, $input->iconMediaId, $game?->icon_media_id);
            $this->guardEngine($input->engine, $game);

            $existing = $game === null
                ? collect()
                : GameMode::withoutBrandScope()->where('game_id', $game->getKey())->get()->keyBy('id');

            $this->guardModes($input->modes, $existing->all());

            $previousIcon = $game?->icon_media_id;
            $previousVersion = $game?->client_version;
            $previousEngine = $game?->engine->value;
            $clientVersion = $input->clientVersion === null || trim($input->clientVersion) === '' ? null : trim($input->clientVersion);

            $created = $game === null;
            $game ??= new Game;
            $game->forceFill([
                'brand_id' => $brandId,
                'name' => $input->name,
                'slug' => $input->slug,
                'engine' => $input->engine,
                'icon_media_id' => $input->iconMediaId,
                'is_active' => $input->isActive,
                'client_version' => $clientVersion,
            ])->save();

            $this->syncModes($game, $input->modes, $existing->all());
            $this->trackIconUsage($game, $previousIcon);

            AfterCommit::dispatch(CatalogueAnnouncement::of($game));
            AfterCommit::dispatch(new GameOpsActionRecorded($created ? 'game-ops.game-created' : 'game-ops.game-updated', (string) $game->getKey(), $brandId, [
                'name' => $game->name,
                'slug' => $game->slug,
                'client_version' => $game->client_version,
                'engine' => $game->engine->value,
                ...($created ? [] : ['client_version_before' => $previousVersion, 'engine_before' => $previousEngine]),
            ]));

            return $game;
        });
    }

    private function guardSlug(string $brandId, string $slug, ?string $exceptId): void
    {
        $taken = Game::withoutBrandScope()
            ->forBrand($brandId)
            ->where('slug', $slug)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'slug' => __('This brand already has a game with that slug.'),
            ]);
        }
    }

    /**
     * A game's engine cannot change in either direction while a session still
     * runs on it (D-GOP-28, C1 #784): to `manual` the session would be left
     * with a server and no handler; to a controlling engine its matches would
     * start leasing mid-event. Finished sessions do not count.
     */
    private function guardEngine(GameEngine $engine, ?Game $game): void
    {
        if ($game === null || $game->engine === $engine) {
            return;
        }

        if (MatchSession::withoutBrandScope()->where('game_id', $game->getKey())->open()->exists()) {
            throw ValidationException::withMessages([
                'engine' => __('This game still has open match sessions. Finish or abandon them before changing its engine.'),
            ]);
        }
    }

    /**
     * An icon the game already wears is not checked again: it passed when it
     * was chosen.
     */
    private function guardIcon(string $brandId, ?string $iconMediaId, ?string $current): void
    {
        if ($iconMediaId === null || $iconMediaId === $current) {
            return;
        }

        if (! $this->media->belongsToBrand($iconMediaId, $brandId)) {
            throw ValidationException::withMessages([
                'iconMediaId' => __('This file belongs to a different brand.'),
            ]);
        }
    }

    /**
     * @param  array<int, GameModeInput>  $modes
     * @param  array<string, GameMode>  $existing
     */
    private function guardModes(array $modes, array $existing): void
    {
        $keys = [];

        foreach (array_values($modes) as $position => $mode) {
            if ($mode->id !== null && ! isset($existing[$mode->id])) {
                throw ValidationException::withMessages([
                    "modes.{$position}.id" => __('This mode does not belong to the game.'),
                ]);
            }

            // The key that will be stored: a saved mode keeps its own.
            $key = $mode->id !== null ? $existing[$mode->id]->key : $mode->key;

            if (in_array($key, $keys, true)) {
                throw ValidationException::withMessages([
                    "modes.{$position}.key" => __('Two modes of one game cannot share a key.'),
                ]);
            }

            $keys[] = $key;
        }
    }

    /**
     * @param  array<int, GameModeInput>  $modes
     * @param  array<string, GameMode>  $existing
     */
    private function syncModes(Game $game, array $modes, array $existing): void
    {
        // Removed first: a mode dropped and a new one with the same key in one
        // save would otherwise hit the (game_id, key) unique index.
        $sentIds = array_values(array_filter(array_map(static fn (GameModeInput $mode): ?string => $mode->id, $modes)));
        $removed = collect($existing)->keys()->diff($sentIds)->values();

        // A mode a match session points at stays: the session's foreign key is
        // `noActionOnDelete()` and the session still needs the mode's template
        // and TTL. Refused here, inside the transaction, instead of letting the
        // delete end in a database error. Taking a game out of use is
        // `RetireGame`, not dropping its modes.
        if ($removed->isNotEmpty() && MatchSession::withoutBrandScope()->whereIn('game_mode_id', $removed->all())->exists()) {
            throw ValidationException::withMessages([
                'modes' => __('A mode with match sessions cannot be removed. Retire the game instead.'),
            ]);
        }

        if ($removed->isNotEmpty()) {
            GameMode::withoutBrandScope()
                ->where('game_id', $game->getKey())
                ->whereIn('id', $removed->all())
                ->delete();
        }

        foreach (array_values($modes) as $position => $input) {
            $mode = $input->id !== null ? $existing[$input->id] : new GameMode;
            $provisioning = $input->effectiveProvisioning();

            $this->guardProvisioning($mode, $provisioning, $position);

            // Only a lease has a template and a TTL; a catalogue mode may name
            // its own lead, a mode played by hand has nothing to lead (A5).
            $mode->forceFill([
                'brand_id' => $game->brand_id,
                'game_id' => $game->getKey(),
                'key' => $mode->exists ? $mode->key : $input->key,
                'name' => $input->name,
                'team_size' => $input->teamSize,
                'provisioning' => $provisioning,
                'spawnpoint_template' => $provisioning->needsLease() ? $input->spawnpointTemplate : null,
                'ttl_seconds' => $provisioning->needsLease() ? $input->ttlSeconds : null,
                'lead_minutes' => $provisioning->provisions() ? $input->leadMinutes : null,
                // Only a provisioned match has a server to run them on (#806).
                'server_commands' => $provisioning->provisions() ? $input->normalizedServerCommands() : null,
                'sort_order' => $position,
            ])->save();
        }
    }

    /**
     * A mode cannot be switched to `none` while an open session of it still
     * waits for, holds or runs on a server: the session would be left with a
     * server nobody provisions or watches the way the desk expects. The same
     * rule as the engine's (C1): finish or abandon them first.
     */
    private function guardProvisioning(GameMode $mode, Provisioning $next, int $position): void
    {
        if (! $mode->exists || $next->provisions() || ! $mode->provisioning->provisions()) {
            return;
        }

        if (MatchSession::withoutBrandScope()->where('game_mode_id', $mode->getKey())->open()->exists()) {
            throw ValidationException::withMessages([
                "modes.{$position}.provisioning" => __('This mode still has open match sessions. Finish or abandon them before switching it to no server.'),
            ]);
        }
    }

    /**
     * Platform's media library counts usages so an image in use is not
     * deleted from under the catalogue (ADR-0035).
     */
    private function trackIconUsage(Game $game, ?string $previous): void
    {
        if ($previous === $game->icon_media_id) {
            return;
        }

        if ($previous !== null) {
            $this->media->releaseUsage($previous, 'game-ops', 'game', (string) $game->getKey());
        }

        if ($game->icon_media_id !== null) {
            $this->media->recordUsage($game->icon_media_id, 'game-ops', 'game', (string) $game->getKey());
        }
    }
}
