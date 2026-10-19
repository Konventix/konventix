<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\ConsoleSso\OidcDiscovery;
use Konventix\Identity\ConsoleSso\OidcSignInFailed;
use Konventix\Identity\Data\ConsoleOidcSettingsData;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\ConsoleOidcSetting;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Saves the console's console-sign-in overrides (#534, spec §6.1). A blank
 * value means "the configuration decides". The secret is kept unless a new
 * one is entered or "remove" is ticked. Switching sign-in on from here
 * requires a discovery document that reads (R9). Audited through
 * `AuditRecorder` with the changed field names and the secret as a flag —
 * never a value (spec §7).
 *
 * Every save also needs `platform.manage-roles`: whoever controls the issuer
 * controls which identity a sign-in resolves to, and with the mapping which
 * roles it gets — issuer control is account control, so the connection is as
 * powerful as role management and is gated like it.
 */
final class SaveConsoleOidcSettings implements AuthorizesRows, AuthorizingAction
{
    public function __construct(
        private readonly OidcDiscovery $discovery,
        private readonly ConsoleOidcSettings $settings,
        private readonly AuditRecorder $audit,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageConsoleSso;
    }

    /**
     * `platform.manage-roles` is a foreign capability string by the
     * cross-module rule, the same one `SaveConsoleOidcRoleMappings` checks.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->can('platform.manage-roles');
    }

    /**
     * @return list<string> the fields that changed (`client_secret` when set or removed)
     *
     * @throws ValidationException
     */
    public function handle(ConsoleOidcSettingsData $data): array
    {
        $row = ConsoleOidcSetting::instance();
        $wasEnabled = $row->exists ? $row->enabled : null;
        $wasIssuer = $row->exists ? $row->issuer : null;
        $hadSecret = $row->exists && $row->client_secret !== null;

        $row->fill([
            'enabled' => $data->enabled,
            'enforce' => $data->enforce,
            'issuer' => self::orNull($data->issuer),
            'client_id' => self::orNull($data->clientId),
            'scopes' => self::orNull($data->scopes),
            'button_label' => self::orNull($data->buttonLabel),
            'groups_claim' => self::orNull($data->groupsClaim),
        ]);

        $secretChange = null;

        if ($data->removeClientSecret) {
            if ($hadSecret) {
                $row->client_secret = null;
                $secretChange = 'removed';
            }
        } elseif (($secret = self::orNull($data->clientSecret)) !== null) {
            $row->client_secret = $secret;
            $secretChange = 'set';
        }

        if ($data->enabled === true && ($wasEnabled !== true || $row->issuer !== $wasIssuer)) {
            $this->ensureDiscoverable($row->issuer ?? config('identity.console_oidc.issuer'));
        }

        $changed = [];

        foreach ($row->getDirty() as $field => $value) {
            if ($field !== 'client_secret' && ($row->exists || $value !== null)) {
                $changed[] = $field;
            }
        }

        if ($changed === [] && $secretChange === null) {
            return [];
        }

        DB::transaction(fn () => $row->save());
        $this->settings->forget();

        $this->audit->record(action: 'identity.console-sso.settings-saved', context: [
            'changed' => $changed === [] ? null : implode(',', $changed),
            'client_secret' => $secretChange,
        ]);

        return $secretChange === null ? $changed : [...$changed, 'client_secret'];
    }

    /**
     * @throws ValidationException
     */
    private function ensureDiscoverable(mixed $issuer): void
    {
        if (! is_string($issuer) || trim($issuer) === '') {
            throw ValidationException::withMessages(['enabled' => [__('Set an issuer before switching console sign-in on.')]]);
        }

        try {
            $this->discovery->metadata(trim($issuer), fresh: true);
        } catch (OidcSignInFailed) {
            throw ValidationException::withMessages(['enabled' => [__('The discovery document of the identity provider could not be read. Test the connection first.')]]);
        }
    }

    private static function orNull(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
