<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleOperator;
use Konventix\Commerce\Data\SaveStripeSettingsData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\StripeSettings;
use Konventix\Commerce\Settlement\Stripe\StripeCredentials;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Sets or replaces this instance's own Stripe account (ADR-0058 point 2).
 * Operator-level, not per brand: Konventix is not a marketplace, so one
 * instance settles into one Stripe account.
 *
 * `updateOrCreate` rather than a partial update — a rotation replaces the
 * pair, and leaving a stale webhook secret beside a new key would verify
 * tomorrow's events against yesterday's endpoint.
 */
final class SaveStripeSettings implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleOperator;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnOperator($actor, (string) ($arguments[0] ?? $arguments['operatorId'] ?? ''));
    }

    public function handle(string $operatorId, SaveStripeSettingsData $data): StripeSettings
    {
        $settings = StripeSettings::query()->updateOrCreate(
            ['operator_id' => $operatorId],
            [
                'secret_key' => $data->secretKey,
                'webhook_secret' => $data->webhookSecret,
                'publishable_key' => $data->publishableKey,
            ],
        );

        // The explicit half of the audit trail (Round 6, D-BATCH): installing
        // the key every payment on this instance is made with changes no
        // domain state anybody subscribes to, and is the strongest candidate
        // in the console for a record of who did it and when. Never the values
        // — the same "whether, never what" the page props follow, so this
        // carries only what the console already shows an operator.
        $this->auditRecorder->record(
            action: 'commerce.stripe-settings.saved',
            subjectId: $operatorId,
            context: [
                'mode' => StripeCredentials::modeOf($data->secretKey),
                'last_four' => substr($data->secretKey, -4),
                'publishable_key_set' => $data->publishableKey !== null,
            ],
        );

        return $settings;
    }
}
