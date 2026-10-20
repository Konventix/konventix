<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Messaging\Bounces\BounceMailboxForm;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Caching\BrandCache;

/**
 * Writes a brand's sender identity, timezone fallback, sending-quota
 * overrides (Task 14) and transport (ADR-0028), and the brand's own bounce
 * mailbox (#562: only with its own transport — switching that off drops the
 * mailbox and its IMAP password; a stored IMAP password is reused only for
 * the same server and username, D11; a change is audited by field name).
 * Runs on the admin host where BrandScope hardens to zero rows, so every
 * query escapes the scope and the brand id is stamped explicitly.
 *
 * The stored transport keeps its password when the form submits none — a
 * secret is entered once, never echoed back for re-submission.
 */
final class UpdateBrandMailSettings implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSenderIdentity;
    }

    /**
     * The row is a brand named by its ULID: it must be inside the console scope.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $arguments[0] ?? null;

        return $this->mayActOnBrand($actor, is_string($brandId) ? $brandId : '');
    }

    public function handle(string $brandId, MailSettingsData $data): BrandMailSettings
    {
        return DB::transaction(function () use ($brandId, $data): BrandMailSettings {
            $settings = BrandMailSettings::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->first();

            $transport = $this->transportFrom($data, $settings?->transport);
            $storedBounce = BounceMailboxForm::storedBounce($settings);
            // D10: no own transport, no bounce mailbox — its password goes too.
            $bounce = BounceMailboxForm::brandConfig($data->useCustomTransport, $data->useBounceMailbox, $data->bounce, $storedBounce);

            if ($settings === null) {
                $settings = new BrandMailSettings;
                $settings->forceFill(['brand_id' => $brandId]);
            }

            $settings->fill([
                'from_name' => $data->fromName,
                'from_address' => $data->fromAddress,
                'reply_to' => $data->replyTo,
                'timezone' => $data->timezone,
                'mail_quota_per_hour' => $data->mailQuotaPerHour,
                'mail_quota_per_day' => $data->mailQuotaPerDay,
                'transport' => $transport,
                'bounce' => $bounce,
            ])->save();

            $this->auditBounce($brandId, $storedBounce, $bounce);

            // The shop footer shows the support address (#97). Forgotten after
            // commit: inside the transaction a concurrent request would
            // re-cache the old address from the uncommitted state.
            DB::afterCommit(fn () => app(BrandCache::class)->forget($brandId, 'support-email'));

            return $settings;
        });
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>|null
     */
    private function transportFrom(MailSettingsData $data, ?array $existing): ?array
    {
        if (! $data->useCustomTransport) {
            return null;
        }

        return [
            'transport' => 'smtp',
            'host' => $data->smtpHost,
            'port' => $data->smtpPort,
            'username' => $data->smtpUsername,
            'password' => $data->smtpPassword ?? $existing['password'] ?? null,
            'scheme' => $data->smtpScheme,
        ];
    }

    /**
     * #562 §9: which bounce fields changed and whether the password did —
     * never a value.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function auditBounce(string $brandId, ?array $before, ?array $after): void
    {
        $fields = ['address', 'verp', 'imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_folder'];
        $changed = array_values(array_filter($fields, static fn (string $field): bool => ($before[$field] ?? null) !== ($after[$field] ?? null)));
        $passwordChanged = ($before['imap_password'] ?? null) !== ($after['imap_password'] ?? null);

        if ($changed === [] && ! $passwordChanged) {
            return;
        }

        $this->audit->record(
            action: 'messaging.bounce-mailbox.saved',
            brandId: $brandId,
            context: [
                'scope' => $brandId,
                'changed' => $changed === [] ? null : implode(',', $changed),
                'password_changed' => $passwordChanged,
            ],
        );
    }
}
