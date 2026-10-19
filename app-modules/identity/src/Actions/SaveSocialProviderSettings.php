<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Identity\Actions\Concerns\ActsAsConsoleOperator;
use Konventix\Identity\Actions\Concerns\AuditsSocialSwitches;
use Konventix\Identity\Data\SaveSocialProviderSettingsData;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Settings\Overrides;
use Konventix\Identity\Social\SocialProviderRegistry;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Identity\Social\UnknownSocialProvider;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Saves the operator's row for one sign-in provider (#533, ADR-0082): the
 * three switches as given (null inherits the configuration) and the
 * provider's own credential fields — write-only (a blank keeps, a clear
 * removes so the environment applies again). Credentials live on the
 * operator row only.
 *
 * Written in the ADR-0015 standard from the start (Identity converts in
 * 0.32.0): operator-only capability, operator console scope, reached only
 * through the dispatcher. Order at the dispatcher: the Data object is
 * validated first, then the capability, then `authorize()` (console scope).
 * The console page is Identity group > "Sign-in providers".
 *
 * One audit entry per save (R8), written after the commit — an audit write
 * never takes part in the caller's rollback — and never carrying a value:
 * the switches that changed and whether each credential changed.
 */
final class SaveSocialProviderSettings implements AuthorizesRows, AuthorizingAction
{
    use ActsAsConsoleOperator;
    use AuditsSocialSwitches;

    /** The audit action of one save; the brand-scope Action of #533 records the same string. */
    public const string AUDIT_ACTION = 'identity.social-provider-settings.saved';

    private const array CREDENTIAL_FIELDS = ['client_id', 'client_secret', 'api_key'];

    public function __construct(
        private readonly AuditRecorder $auditRecorder,
        private readonly SocialProviderRegistry $registry,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSocialProviders;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActAsOperator($actor);
    }

    /**
     * @throws UnknownSocialProvider for a provider nobody registered
     */
    public function handle(string $provider, SaveSocialProviderSettingsData $data): SocialProviderSetting
    {
        $fields = array_keys($this->registry->get($provider)->credentialConfigKeys());

        /** @var array{0: SocialProviderSetting, 1: array<string, scalar|null>} $result */
        $result = DB::transaction(function () use ($provider, $data, $fields): array {
            $id = SocialProviderSetting::query()->firstOrCreate(['brand_id' => null, 'provider' => $provider])->getKey();
            $row = SocialProviderSetting::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            $before = ['signup' => $row->signup, 'login' => $row->login, 'link' => $row->link];
            $after = ['signup' => $data->signup, 'login' => $data->login, 'link' => $data->link];

            $updates = $after;
            $credentialChanges = [];

            foreach (self::CREDENTIAL_FIELDS as $field) {
                if (! in_array($field, $fields, true)) {
                    continue;
                }

                $old = $this->storedCredential($row, $field);
                $typed = $data->credential($field);
                $new = $data->clears($field) ? null : (Overrides::filled($typed) ? trim((string) $typed) : $old);

                $updates[$field] = $new;
                $credentialChanges[$field.'_changed'] = $new !== $old;
            }

            $row->forceFill($updates)->save();

            return [$row, [
                'provider' => $provider,
                'scope' => 'operator',
                ...$this->switchChanges($before, $after),
                ...$credentialChanges,
            ]];
        });

        [$row, $context] = $result;

        $this->auditRecorder->record(
            action: self::AUDIT_ACTION,
            subjectId: (string) $row->getKey(),
            context: $context,
        );

        app(SocialProviderSettings::class)->forget();

        return $row;
    }

    /**
     * The stored value, or null for one that no longer decrypts (an APP_KEY
     * rotated without re-entering it): such a credential counts as not set
     * (`SocialProviderSettings` does the same), so the save replaces it
     * instead of failing. The corrupt column is cleared and the model's
     * original synced, so Eloquent's dirty check never decrypts it.
     */
    private function storedCredential(SocialProviderSetting $row, string $field): ?string
    {
        try {
            return $row->credential($field);
        } catch (DecryptException) {
            SocialProviderSetting::query()->whereKey($row->getKey())->toBase()->update([$field => null]);
            $row->setRawAttributes([...$row->getAttributes(), $field => null], true);

            return null;
        }
    }
}
