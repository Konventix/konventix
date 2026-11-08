<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Data\LppsBrandSettingsData;
use Konventix\Event\Events\LppsSettingsRecorded;
use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

/**
 * Saves a brand's LAN Party Publishing settings (D-PUB-02, #757): the switch
 * and the Steam and Discord links of the standard's organisation. The right
 * is the one that edits the brand itself (`platform.manage-brands`); the
 * brand must sit inside the console scope. `brand_id` is explicit, the admin
 * host resolves none (ADR-0029).
 *
 * The brand's whole cache version moves after commit, not only the LPPS
 * scope: pages served from the guest page cache carry the discovery link in
 * their head, and a switch must reach them.
 */
final class SaveLppsBrandSettings implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBrands;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brand = $arguments[0] ?? null;

        // A `Brand` is its own row: it carries no `brand_id` for the shared row check.
        return $brand instanceof Brand && $this->mayActOnBrand($actor, (string) $brand->getKey());
    }

    public function handle(Brand $brand, LppsBrandSettingsData $data): LppsBrandSettings
    {
        return DB::transaction(function () use ($brand, $data): LppsBrandSettings {
            $settings = LppsBrandSettings::forBrand((string) $brand->getKey());
            $settings->brand_id = (string) $brand->getKey();

            $settings->fill([
                'enabled' => $data->enabled,
                'steam_group_url' => $data->steamGroupUrl,
                'discord_invite_url' => $data->discordInviteUrl,
            ])->save();

            LppsSettingsRecorded::dispatch('lpps.settings-saved', (string) $brand->getKey(), [
                'enabled' => $settings->enabled,
                'steam_group_set' => $settings->steam_group_url !== null,
                'discord_invite_set' => $settings->discord_invite_url !== null,
            ]);

            DB::afterCommit(static function () use ($brand): void {
                app(BrandCache::class)->bump((string) $brand->getKey());
            });

            return $settings;
        });
    }
}
