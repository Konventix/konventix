<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Concerns\ProfileValidationRules;
use Konventix\Identity\Concerns\SignupConsentRules;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a provider could not tell us and the person has to (ADR-0009: one Data
 * object per form, and the only source of its rules and its TypeScript type).
 *
 * Steam asserts no email address, so an account made this way still needs one
 * — for verification, password reset, and every notice Messaging sends. The
 * display name is asked for rather than taken from the provider because a
 * deployment without a Steam Web API key has no profile to read, and because a
 * Steam persona is not necessarily what somebody wants shown at an event.
 *
 * No password field, deliberately: this account is reached through the
 * provider. A password can be adopted later through the ordinary reset flow.
 *
 * Reuses the same rule Concerns as registration, so the two ways into an
 * account cannot drift on what a valid name or address looks like —
 * including `emailFormatRules()`, the format-only half of `emailRules()`
 * (ADR-0016/#18): no `Rule::unique(User::class)` here either, for the same
 * reason `RegisterData` drops it. A signup naming an address that already
 * exists is still refused rather than linked — see the controller for why
 * that refusal is correct here rather than an invitation to link the
 * accounts — but the refusal itself must not be visible to whoever typed
 * the address, so `CompleteSocialSignup` answers the "does this address
 * exist" question the same way `CreateNewUser` does.
 *
 * #350 option A: `consents` carries one tick per policy version the brand
 * requires at signup, keyed by version id (`SignupConsentRules`). A missing
 * tick is a validation error on `consents.<version id>`, raised before the
 * duplicate-address check, so it reads the same for a fresh and an existing
 * address (ADR-0016). The Action hands `acceptedPolicyVersionIds()` to
 * `SignupLegalTexts::recordAgreement()` in the account's own transaction.
 */
#[TypeScript]
final class CompleteSocialSignupData extends Data
{
    use ProfileValidationRules;
    use SignupConsentRules;

    public function __construct(
        public readonly string $name,
        public readonly string $username,
        public readonly string $email,
        /** @var array<string, mixed> */
        public readonly array $consents = [],
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => self::nameRules(),
            'username' => self::usernameRules(),
            'email' => self::emailFormatRules(),
            // Replaces the `required|array` laravel-data infers whenever the key
            // is posted: the form sends `{}` when it shows no box (#350).
            'consents' => ['sometimes', 'array'],
            ...self::signupConsentRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return array_merge(self::usernameMessages(), self::signupConsentMessages());
    }

    /**
     * @return list<string>
     */
    public function acceptedPolicyVersionIds(): array
    {
        return self::acceptedIdsIn($this->consents);
    }
}
