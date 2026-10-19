<?php

declare(strict_types=1);

namespace Konventix\Identity\Social;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Konventix\Identity\Data\ProviderOfferData;
use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Enums\SwitchSource;
use Konventix\Identity\Enums\ValueSource;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Settings\Overrides;

/**
 * The one answer to "may this person sign up / log in / link with this
 * provider here, and with which credentials" (#533, ADR-0082).
 *
 * Switch: brand row ?? operator row ?? `identity.social.providers.<p>.<a>`,
 * and false whenever the provider is unavailable (a required credential does
 * not resolve) — and sign-up never without log-in (rule 1). Credential:
 * operator row ?? `services.<p>.*`. The console host resolves no brand, so
 * the operator's values apply there; that is not a special case.
 *
 * Bound `scoped()` (the shape of Commerce's `StripeCredentials`): the table
 * is read at most once per request — it holds one row per provider and
 * brand — and Octane forgets the instance between requests, so a value saved
 * in the console is live on the next one. An Action that writes calls
 * `forget()` so the rest of its own request reads the new rows. The
 * environment half is not memoised.
 *
 * Values leave only towards the drivers (`credentials()`); everything a page
 * may know is derived here — `source()`, `switchSource()`, `available()`,
 * `missingCredentials()`, `offered()`.
 */
final class SocialProviderSettings
{
    /** @var Collection<string, SocialProviderSetting>|null */
    private ?Collection $rows = null;

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly SocialProviderRegistry $registry,
    ) {}

    public function allows(string $provider, SocialAction $action, ?string $brandId = null): bool
    {
        if (! $this->available($provider)) {
            return false;
        }

        if ($action === SocialAction::Signup && ! $this->switchValue($provider, SocialAction::Login, $brandId)) {
            return false;
        }

        return $this->switchValue($provider, $action, $brandId);
    }

    public function available(string $provider): bool
    {
        return $this->registry->has($provider) && $this->missingCredentials($provider) === [];
    }

    /**
     * @return list<string>
     */
    public function missingCredentials(string $provider): array
    {
        if (! $this->registry->has($provider)) {
            return [];
        }

        $credentials = $this->credentials($provider);

        return array_values(array_filter(
            $this->registry->get($provider)->requiredCredentials(),
            static fn (string $field): bool => $credentials->get($field) === null,
        ));
    }

    public function credentials(string $provider): SocialCredentials
    {
        $value = fn (string $field): ?string => $this->resolveCredential($provider, $field);

        return new SocialCredentials(
            clientId: $value('client_id'),
            clientSecret: $value('client_secret'),
            apiKey: $value('api_key'),
        );
    }

    public function source(string $provider, string $field): ValueSource
    {
        $configKey = $this->credentialConfigKey($provider, $field);

        if ($configKey === null) {
            return ValueSource::None;
        }

        return Overrides::textSource($this->storedCredential($provider, $field), $this->config->get($configKey));
    }

    public function configDefault(string $provider, SocialAction $action): bool
    {
        return (bool) $this->config->get("identity.social.providers.{$provider}.{$action->value}", false);
    }

    public function operatorValue(string $provider, SocialAction $action): ?bool
    {
        return $this->row(null, $provider)?->switchFor($action);
    }

    public function brandValue(string $brandId, string $provider, SocialAction $action): ?bool
    {
        return $this->row($brandId, $provider)?->switchFor($action);
    }

    /**
     * The switch as configured, before availability and rule 1 — what the
     * console shows as the inherited value.
     */
    public function switchValue(string $provider, SocialAction $action, ?string $brandId = null): bool
    {
        return Overrides::flag(
            $this->configDefault($provider, $action),
            $brandId === null ? null : $this->brandValue($brandId, $provider, $action),
            $this->operatorValue($provider, $action),
        );
    }

    public function switchSource(string $provider, SocialAction $action, ?string $brandId = null): SwitchSource
    {
        if ($brandId !== null && $this->brandValue($brandId, $provider, $action) !== null) {
            return SwitchSource::Brand;
        }

        return $this->operatorValue($provider, $action) !== null ? SwitchSource::Operator : SwitchSource::Config;
    }

    /**
     * Every registered provider a page may render for this brand: log-in or
     * link allowed (sign-up implies log-in), with all three effective flags.
     *
     * @return list<ProviderOfferData>
     */
    public function offered(?string $brandId): array
    {
        $offers = [];

        foreach ($this->registry->all() as $provider) {
            $key = $provider->key();
            $login = $this->allows($key, SocialAction::Login, $brandId);
            $link = $this->allows($key, SocialAction::Link, $brandId);

            if (! $login && ! $link) {
                continue;
            }

            $offers[] = new ProviderOfferData(
                provider: $key,
                label: $provider->label(),
                signup: $this->allows($key, SocialAction::Signup, $brandId),
                login: $login,
                link: $link,
            );
        }

        return $offers;
    }

    public function forget(): void
    {
        $this->rows = null;
    }

    private function resolveCredential(string $provider, string $field): ?string
    {
        $configKey = $this->credentialConfigKey($provider, $field);

        if ($configKey === null) {
            return null;
        }

        return Overrides::text($this->storedCredential($provider, $field), $this->config->get($configKey));
    }

    /**
     * The operator row's value, or null when there is none or the ciphertext
     * cannot be opened (a rotated APP_KEY, a corrupt value): an undecryptable
     * credential is not set, so the environment applies and no page 500s.
     */
    private function storedCredential(string $provider, string $field): ?string
    {
        try {
            return $this->row(null, $provider)?->credential($field);
        } catch (DecryptException) {
            return null;
        }
    }

    private function credentialConfigKey(string $provider, string $field): ?string
    {
        if (! $this->registry->has($provider)) {
            return null;
        }

        return $this->registry->get($provider)->credentialConfigKeys()[$field] ?? null;
    }

    private function row(?string $brandId, string $provider): ?SocialProviderSetting
    {
        $this->rows ??= SocialProviderSetting::query()->get()->keyBy(
            static fn (SocialProviderSetting $row): string => self::key($row->brand_id, $row->provider),
        );

        return $this->rows->get(self::key($brandId, $provider));
    }

    private static function key(?string $brandId, string $provider): string
    {
        return ($brandId ?? '*').'|'.$provider;
    }
}
