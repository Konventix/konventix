<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Konventix\Identity\Models\ConsoleOidcSetting;

/**
 * Where each console sign-in value comes from (#534, ADR-0083) — the one
 * place that answers it, in the shape of Commerce's `StripeCredentials`: a
 * non-null value on the console's settings row wins, otherwise configuration
 * (`identity.console_oidc.*`, filled from the chart's `consoleOidc.*` values
 * and the `social` secret group). An empty string counts as unset; a stored
 * `false` is a value and wins over a configured `true`.
 *
 * The break-glass list is configuration only: the page that could change it
 * is the one it exists to get people back into.
 *
 * Bound `scoped()`: the row is read at most once per request and forgotten
 * between requests under Octane, so a console change is live on the very
 * next request. "Whether, never what": `clientSecret()` is for the token
 * request only; pages get `hasClientSecret()` and `source()`.
 */
final class ConsoleOidcSettings
{
    public const string SOURCE_DATABASE = 'database';

    public const string SOURCE_ENVIRONMENT = 'environment';

    public const string SOURCE_NONE = 'none';

    /** The overridable fields: column on the row = key under `identity.console_oidc`. */
    public const array FIELDS = ['enabled', 'enforce', 'issuer', 'client_id', 'client_secret', 'scopes', 'button_label', 'groups_claim'];

    private const string DEFAULT_BUTTON_LABEL = 'Single Sign-On';

    private const string DEFAULT_GROUPS_CLAIM = 'groups';

    private ?ConsoleOidcSetting $row = null;

    private bool $loaded = false;

    public function __construct(private readonly ConfigRepository $config) {}

    /** The console's row, read at most once per request. */
    public function row(): ?ConsoleOidcSetting
    {
        if (! $this->loaded) {
            $this->row = ConsoleOidcSetting::current();
            $this->loaded = true;
        }

        return $this->row;
    }

    /** Drops the memoised row, so the rest of a request reads what was just written. */
    public function forget(): void
    {
        $this->row = null;
        $this->loaded = false;
    }

    public function enabled(): bool
    {
        return $this->flag('enabled');
    }

    public function enforce(): bool
    {
        return $this->flag('enforce');
    }

    /**
     * Password, passkey and reset on the console host are for the
     * break-glass list only (spec §6.2) — once single sign-on can actually
     * start: enabled, enforced and configured (issuer, client id and secret
     * resolve). An enforced but unconfigured console leaves password login
     * open, otherwise nobody could ever get in. Independent of whether
     * discovery currently resolves: a broken IdP never opens password login.
     */
    public function ssoOnly(): bool
    {
        return $this->enabled() && $this->enforce() && $this->configured();
    }

    public function issuer(): ?string
    {
        return $this->text('issuer');
    }

    public function clientId(): ?string
    {
        return $this->text('client_id');
    }

    /** For the token request only — never a page prop, a log line or an audit row. */
    public function clientSecret(): ?string
    {
        return $this->text('client_secret');
    }

    public function hasClientSecret(): bool
    {
        return $this->clientSecret() !== null;
    }

    /** Issuer, client id and secret: what a sign-in needs before it can start. */
    public function configured(): bool
    {
        return $this->issuer() !== null && $this->clientId() !== null && $this->hasClientSecret();
    }

    /**
     * The scopes to ask for, `openid` always first (without it there is no
     * ID token). Spaces and commas both separate.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        $scopes = preg_split('/[\s,]+/', (string) $this->text('scopes'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(['openid', ...$scopes]));
    }

    public function buttonLabel(): string
    {
        return $this->text('button_label') ?? self::DEFAULT_BUTTON_LABEL;
    }

    public function groupsClaim(): string
    {
        return $this->text('groups_claim') ?? self::DEFAULT_GROUPS_CLAIM;
    }

    /**
     * The break-glass addresses, lower-cased and trimmed, blanks and
     * duplicates dropped. A comma-separated string (the env value) or an
     * array (a config override) both work.
     *
     * @return list<string>
     */
    public function breakGlassEmails(): array
    {
        $raw = $this->config->get('identity.console_oidc.break_glass_emails');
        $entries = is_array($raw) ? $raw : explode(',', is_string($raw) ? $raw : '');
        $emails = [];

        foreach ($entries as $entry) {
            $email = is_string($entry) ? mb_strtolower(trim($entry)) : '';

            if ($email !== '' && ! in_array($email, $emails, true)) {
                $emails[] = $email;
            }
        }

        return $emails;
    }

    public function isBreakGlass(?string $email): bool
    {
        return $email !== null && in_array(mb_strtolower(trim($email)), $this->breakGlassEmails(), true);
    }

    /**
     * Where the value in effect comes from, for the console page.
     *
     * @return self::SOURCE_*
     */
    public function source(string $field): string
    {
        if (self::filled($this->rowValue($field))) {
            return self::SOURCE_DATABASE;
        }

        return self::filled($this->config->get('identity.console_oidc.'.$field))
            ? self::SOURCE_ENVIRONMENT
            : self::SOURCE_NONE;
    }

    /** A switch as configuration alone says it — what "Default" means on the page. */
    public function configurationFlag(string $field): bool
    {
        return filter_var($this->config->get('identity.console_oidc.'.$field), FILTER_VALIDATE_BOOL);
    }

    /**
     * The row's value, or null. A stored secret that no longer decrypts (the
     * APP_KEY changed) counts as unset: the login page must never answer 500.
     */
    private function rowValue(string $field): mixed
    {
        try {
            return $this->row()?->getAttribute($field);
        } catch (DecryptException) {
            return null;
        }
    }

    private function value(string $field): mixed
    {
        $fromRow = $this->rowValue($field);

        return self::filled($fromRow) ? $fromRow : $this->config->get('identity.console_oidc.'.$field);
    }

    private function flag(string $field): bool
    {
        return filter_var($this->value($field), FILTER_VALIDATE_BOOL);
    }

    private function text(string $field): ?string
    {
        $value = $this->value($field);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function filled(mixed $value): bool
    {
        return $value !== null && ! (is_string($value) && trim($value) === '');
    }
}
