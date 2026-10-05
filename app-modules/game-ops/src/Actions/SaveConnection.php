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
 * ADR-0028) — unless the base URL or the token URL changes: a stored secret
 * belongs to the endpoint it was entered for, so a moved endpoint never
 * inherits it (#114, final review M1). A blank configuration field clears
 * it, and `clearWebhookHmac` drops the webhook secret on purpose. Any change
 * to the URL or a secret forgets the last connection test, which tested
 * something else.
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
            $baseUrl = rtrim($input->baseUrl, '/');

            $writeOnly = $kind->writeOnlyKeys();

            // A stored secret belongs to the endpoint it was entered for. When
            // the base URL or the token URL moves, a blank write-only field
            // clears it instead of keeping it, so nobody can repoint the
            // connection at their own host and have "Test connection" send it
            // there: the new endpoint gets the secret only when it is typed in
            // again.
            $endpointMoved = $connection->exists && (
                $connection->base_url !== $baseUrl
                || (array_key_exists('token_url', $kind->secretKeys())
                    && $this->endpointValue($stored['token_url'] ?? null) !== $this->endpointValue($input->tokenUrl))
            );

            foreach ($kind->secretKeys() as $key => $property) {
                $value = $input->{$property};
                $blank = ! is_string($value) || trim($value) === '';

                if (in_array($key, $writeOnly, true)) {
                    // The browser never had a write-only secret to send back:
                    // blank keeps the stored one, unless the endpoint moved.
                    if (! $blank) {
                        $secrets[$key] = $value;
                    } elseif ($endpointMoved) {
                        unset($secrets[$key]);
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

    /** A URL field as stored for comparison: blank is "not set". */
    private function endpointValue(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
