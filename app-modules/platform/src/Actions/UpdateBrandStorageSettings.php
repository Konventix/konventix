<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Data\BrandStorageSettingsData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\MediaItem;

/**
 * Writes (or clears) a brand's own object storage (ADR-0043 point 6). Runs on
 * the admin host where BrandScope hardens to zero rows, so every query
 * escapes the scope and the brand id is stamped explicitly.
 *
 * Clearing puts the brand back on the deployment's media disk for NEW
 * uploads and moves nothing: existing items keep the disk recorded on their
 * own row, and would stop resolving if their settings vanished — so this
 * refuses to clear while any item still lives on the brand's bucket, and
 * names `storage:migrate` as the way out.
 *
 * Repointing is the same hazard (S2): changing the bucket, endpoint, prefix,
 * public URL or direct-serving flag while files live there makes every one of
 * them resolve from the new target. A token gets the same refusal as a
 * clear; changing only the key and secret stays open. The console is not
 * restricted: moving storage on purpose is a person's job.
 */
final class UpdateBrandStorageSettings implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageStorageSettings;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActAsOperator($actor) && $this->mayActOnBrand($actor, is_string($arguments[0] ?? null) ? $arguments[0] : null);
    }

    public function handle(string $brandId, BrandStorageSettingsData $data): ?BrandStorageSetting
    {
        return DB::transaction(function () use ($brandId, $data): ?BrandStorageSetting {
            $settings = BrandStorageSetting::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->first();

            if (! $data->useOwnStorage) {
                $this->clear($brandId, $settings);
                $this->record($brandId, ['own_storage' => false]);

                return null;
            }

            $secret = $data->secretAccessKey ?? ($settings?->credentials['secret'] ?? null);

            if ($secret === null) {
                throw ValidationException::withMessages([
                    'secretAccessKey' => __('A secret access key is required the first time this brand gets its own storage.'),
                ]);
            }

            if ($settings !== null) {
                $this->refuseRepointingForToken($brandId, $settings, $data);
            }

            if ($settings === null) {
                $settings = new BrandStorageSetting;
                $settings->forceFill(['brand_id' => $brandId]);
            }

            $settings->fill([
                'bucket' => $data->bucket,
                'region' => $data->region,
                'endpoint' => $data->endpoint,
                'prefix' => $data->prefix ?: 'media',
                'use_path_style_endpoint' => $data->usePathStyleEndpoint,
                'public_direct' => $data->publicDirect,
                'url' => $data->url,
                'credentials' => ['key' => (string) $data->accessKeyId, 'secret' => $secret],
            ])->save();

            // Never the secret, and the endpoint by host only: a URL may carry more than a host.
            $this->record($brandId, [
                'own_storage' => true,
                'bucket' => $data->bucket,
                'region' => $data->region,
                'endpoint_host' => $data->endpoint === null ? null : parse_url($data->endpoint, PHP_URL_HOST),
                'public_direct' => $data->publicDirect,
                'secret_changed' => $data->secretAccessKey !== null,
            ]);

            return $settings;
        });
    }

    /** @param  array<string, scalar|null>  $context */
    private function record(string $brandId, array $context): void
    {
        AfterCommit::dispatch(new PlatformActionRecorded('platform.storage-settings-saved', $brandId, $brandId, $context));
    }

    private function refuseRepointingForToken(string $brandId, BrandStorageSetting $settings, BrandStorageSettingsData $data): void
    {
        if (app(ActorContext::class)->current()?->type !== ActorType::ApiToken) {
            return;
        }

        $changed = null;

        foreach ([
            'bucket' => [$settings->bucket, $data->bucket],
            'region' => [$settings->region, $data->region],
            'endpoint' => [$settings->endpoint, $data->endpoint],
            'usePathStyleEndpoint' => [(bool) $settings->use_path_style_endpoint, $data->usePathStyleEndpoint],
            'prefix' => [$settings->prefix, $data->prefix ?: 'media'],
            'url' => [$settings->url, $data->url],
            'publicDirect' => [(bool) $settings->public_direct, $data->publicDirect],
        ] as $field => [$stored, $incoming]) {
            if (($stored === '' ? null : $stored) !== ($incoming === '' ? null : $incoming)) {
                $changed = $field;

                break;
            }
        }

        if ($changed === null) {
            return;
        }

        $remaining = $this->filesOnOwnBucket($brandId);

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                $changed => __(
                    ':count file(s) still live in this brand\'s own bucket. Move them first with `storage:migrate`, or they resolve from the wrong place.',
                    ['count' => $remaining],
                ),
            ]);
        }
    }

    private function filesOnOwnBucket(string $brandId): int
    {
        return MediaItem::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('disk', 'media:'.$brandId)
            ->count();
    }

    private function clear(string $brandId, ?BrandStorageSetting $settings): void
    {
        if ($settings === null) {
            return;
        }

        $remaining = $this->filesOnOwnBucket($brandId);

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                'useOwnStorage' => __(
                    ':count file(s) still live in this brand\'s own bucket. Move them first with `storage:migrate`, or they become unreadable.',
                    ['count' => $remaining],
                ),
            ]);
        }

        $settings->delete();
    }
}
