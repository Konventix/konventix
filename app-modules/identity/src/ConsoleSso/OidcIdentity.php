<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Illuminate\Support\Str;

/**
 * A verified console sign-in as the provider asserted it (#534, spec §4–§5).
 * An instance existing means the token passed every check. The subject key
 * `iss|sub` is what `social_identities.provider_user_id` stores under the
 * provider `oidc`; groups are a list whatever the claim's shape (a single
 * string is one group, numbers become strings, blanks drop) and are
 * compared exactly later (R8).
 */
final readonly class OidcIdentity
{
    public const string PROVIDER = 'oidc';

    /** `social_identities.provider_user_id` is a varchar(255). */
    private const int MAX_KEY_LENGTH = 255;

    /** The `users.name` and `users.email` columns (C15). */
    private const int MAX_COLUMN_LENGTH = 255;

    /**
     * @param  list<string>  $groups
     */
    public function __construct(
        public string $issuer,
        public string $subject,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name,
        public ?string $preferredUsername,
        public array $groups,
    ) {}

    /**
     * @param  array<string, mixed>  $claims
     *
     * @throws OidcSignInFailed
     */
    public static function ofClaims(array $claims, string $groupsClaim): self
    {
        $issuer = $claims['iss'] ?? null;
        $subject = $claims['sub'] ?? null;

        if (! is_string($issuer) || $issuer === '' || ! is_string($subject) || $subject === '') {
            throw new OidcSignInFailed('claims_missing');
        }

        $identity = new self(
            issuer: $issuer,
            subject: $subject,
            email: self::email($claims['email'] ?? null),
            emailVerified: in_array($claims['email_verified'] ?? false, [true, 'true'], true),
            name: self::name($claims['name'] ?? null),
            preferredUsername: self::text($claims['preferred_username'] ?? null),
            groups: self::groups($claims[$groupsClaim] ?? []),
        );

        if (strlen($identity->subjectKey()) > self::MAX_KEY_LENGTH) {
            throw new OidcSignInFailed('subject_too_long');
        }

        return $identity;
    }

    public function subjectKey(): string
    {
        return $this->issuer.'|'.$this->subject;
    }

    /** Spec §4.4: `name`, else `preferred_username`, else the address's local part. */
    public function displayName(): string
    {
        $fallback = Str::before((string) $this->email, '@');

        return $this->name ?? $this->preferredUsername ?? ($fallback !== '' ? $fallback : 'member');
    }

    /** C15: `users.email` is a varchar(255); a longer claim is treated as absent. */
    private static function email(mixed $value): ?string
    {
        $email = self::text($value);

        return $email !== null && mb_strlen($email) <= self::MAX_COLUMN_LENGTH ? $email : null;
    }

    /** C15: `users.name` is a varchar(255); a longer claim is cut, not refused. */
    private static function name(mixed $value): ?string
    {
        $name = self::text($value);

        return $name !== null ? trim(mb_substr($name, 0, self::MAX_COLUMN_LENGTH)) : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return list<string>
     */
    private static function groups(mixed $raw): array
    {
        $entries = is_array($raw) ? $raw : [$raw];
        $groups = [];

        foreach ($entries as $entry) {
            $group = is_string($entry) || is_int($entry) ? trim((string) $entry) : '';

            if ($group !== '' && ! in_array($group, $groups, true)) {
                $groups[] = $group;
            }
        }

        return $groups;
    }
}
