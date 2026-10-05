<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Data\ConnectionInput;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Creates or updates a brand's connection of one kind (design §4.2). Only
 * the kind's own keys are kept. A blank write-only secret keeps the stored
 * value — the console never had it to send back (`MailSettingsData`'s rule,
 * ADR-0028) — while a blank configuration field clears it, and
 * `clearWebhookHmac` drops the webhook secret on purpose. Any change to the URL or a secret forgets the last connection
 * test, which tested something else.
 *
 * The row is locked for the read-merge-write, so two saves of the same
 * connection cannot lose one of their secrets.
 */
final class SaveConnection implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageConnections;
    }

    public function handle(string $brandId, ConnectionKind $kind, ConnectionInput $input): GameOpsConnection
    {
        return DB::transaction(function () use ($brandId, $kind, $input): GameOpsConnection {
            /** @var GameOpsConnection $connection */
            $connection = GameOpsConnection::withoutBrandScope()
                ->forBrand($brandId)
                ->where('kind', $kind->value)
                ->lockForUpdate()
                ->first() ?? new GameOpsConnection;

            $stored = $connection->secrets ?? [];
            $secrets = $stored;

            $writeOnly = $kind->writeOnlyKeys();

            foreach ($kind->secretKeys() as $key => $property) {
                $value = $input->{$property};
                $blank = ! is_string($value) || trim($value) === '';

                if (in_array($key, $writeOnly, true)) {
                    // The browser never had a write-only secret to send back:
                    // blank keeps the stored one.
                    if (! $blank) {
                        $secrets[$key] = $value;
                    }

                    continue;
                }

                // Configuration is shown, so a blank field means "clear it".
                if ($blank) {
                    unset($secrets[$key]);
                } else {
                    $secrets[$key] = $value;
                }
            }

            if ($input->clearWebhookHmac && $kind === ConnectionKind::Spawnpoint && trim((string) $input->webhookHmac) === '') {
                unset($secrets['webhook_hmac']);
            }

            $baseUrl = rtrim($input->baseUrl, '/');
            $changed = ! $connection->exists || $connection->base_url !== $baseUrl || $secrets !== $stored;

            $connection->forceFill([
                'brand_id' => $brandId,
                'kind' => $kind,
                'base_url' => $baseUrl,
                'secrets' => $secrets === [] ? null : $secrets,
            ]);

            if ($changed) {
                $connection->forceFill(['last_tested_at' => null, 'last_test_outcome' => null]);
            }

            $connection->save();

            return $connection;
        });
    }
}
