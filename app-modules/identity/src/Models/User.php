<?php

declare(strict_types=1);

namespace Konventix\Identity\Models;

use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Konventix\Identity\Data\AccountPreferencesData;
use Konventix\Identity\Database\Factories\UserFactory;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Mail\AuthMailer;
use Konventix\Identity\Profile\PlaceholderEmail;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * The person behind an account: authentication, profile, preferences.
 *
 * KEEP THIS MODEL SLIM. LanCore's User imported models from 13 domains and grew
 * to 30 methods, and that is what blocked modularisation there
 * (lessons-from-lancore #2). Domain-specific relations do not belong here — a
 * module that needs to know something about a user maintains its own read model
 * (StafferProfile, ShopperProfile, ...) populated from Identity's events
 * (ADR-0004).
 *
 * Concretely: no registrations(), no orders(), no shifts(), no achievements().
 * If you are about to add a relation to another module's table, what you
 * actually want is a read model in that module.
 *
 * Users are deliberately NOT brand-scoped. A person may take part across
 * several brands; brand-specific facts about them live in the module that owns
 * that relationship.
 *
 * @property string $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $email_first_verified_at
 * @property Carbon|null $email_undeliverable_at
 * @property string|null $email_undeliverable_reason
 * @property string|null $password
 * @property string $username
 * @property string|null $tagline
 * @property string|null $status_emoji
 * @property array<string, string>|null $social_links
 * @property ProfileVisibility $profile_visibility
 * @property bool $listed_in_attendees
 * @property bool $show_seat_publicly
 * @property string|null $locale
 * @property string|null $timezone
 * @property AccountState $state
 * @property string|null $merged_into_user_id
 * @property AccountPreferencesData $preferences
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'username', 'tagline', 'status_emoji', 'social_links', 'profile_visibility', 'listed_in_attendees', 'show_seat_publicly', 'locale', 'timezone', 'preferences'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, PasskeyUser
{
    /**
     * `PasskeyAuthenticatable` (Fortify's, over `laravel/passkeys`) adds
     * `passkeys()`, the WebAuthn user handle and the two names an
     * authenticator shows. It belongs on the slim model for the same reason
     * `TwoFactorAuthenticatable` and `socialIdentities()` do: a passkey is
     * a way of proving who this account is, which is what Identity owns —
     * not a fact about the person another module keeps as a read model.
     * The relation points at Identity's own `passkeys` table
     * (`Models\Passkey`, via `Passkeys::usePasskeyModel()`).
     *
     * @use HasFactory<UserFactory>
     */
    use HasFactory, HasRoles, HasUlids, MustVerifyEmailTrait, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_first_verified_at' => 'datetime',
            'email_undeliverable_at' => 'datetime',
            'password' => 'hashed',
            'social_links' => 'array',
            'profile_visibility' => ProfileVisibility::class,
            'listed_in_attendees' => 'boolean',
            'show_seat_publicly' => 'boolean',
            'state' => AccountState::class,
            'preferences' => AccountPreferencesData::class.':default',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * The person's own locale, `null` while it follows the brand (ADR-0068
     * §4). Platform's `LocaleResolver` reads it through this contract rather
     * than importing this model (ADR-0004); Laravel's notification and mail
     * senders honour it too, which the resolver's chain already puts first.
     */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * The ways into this account that are not an email and a password.
     *
     * The one relation on this model that points at another table, and it
     * stays because it points at Identity's own — social login is
     * authentication, which is what this module owns. It is not the thin end
     * of the wedge the class docblock warns about; a relation to another
     * *module's* table still belongs in that module's read model.
     *
     * @return HasMany<SocialIdentity, $this>
     */
    public function socialIdentities(): HasMany
    {
        return $this->hasMany(SocialIdentity::class);
    }

    /**
     * Whether this account can be reached by password at all.
     *
     * False for an account created through a social provider and never given
     * one. Callers use this rather than testing `password !== null` so the
     * question reads the way it is meant: "is there a password login here?"
     */
    public function hasPassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    /**
     * Whether the address on this row is a stand-in rather than one the
     * person gave us (#293). Such an account can sign in — through Steam,
     * which is how it got here — but is asked for a real address before it
     * reaches anything behind `verified`, and no mail is ever sent to it.
     */
    public function hasPlaceholderEmail(): bool
    {
        return PlaceholderEmail::is($this->email);
    }

    /**
     * Whether mail to this address is known not to arrive (#529): a hard
     * bounce recorded on the suppression list, or an operator who marked it.
     * Ended by a different address (the `saving` hook below) or by
     * `Actions\ClearEmailUndeliverable`.
     */
    public function isEmailUndeliverable(): bool
    {
        return $this->email_undeliverable_at !== null;
    }

    /**
     * Whether this account has to give a new address before it goes on: a
     * stand-in (#293) or one that does not arrive (#529). The one question the
     * login redirects, the address form and its guard ask.
     */
    public function mustChangeEmail(): bool
    {
        return $this->hasPlaceholderEmail() || $this->isEmailUndeliverable();
    }

    /**
     * "Verified" means a verified address that still arrives (#529, U2). A
     * marked account counts as unverified even when `email_verified_at` is
     * set - an old link followed later sets it again - so Fortify's notice
     * never bounces a marked account away, the shared prop and the `verified`
     * gates agree, and only a new address (or the console) ends the state.
     */
    public function hasVerifiedEmail(): bool
    {
        return ! $this->isEmailUndeliverable() && $this->email_verified_at !== null;
    }

    /**
     * Resolve the factory explicitly: Laravel's convention-based lookup only
     * works for models living under the `App\Models` namespace.
     */
    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * Whether this account has had a confirmed address before (#648): an
     * address waiting for confirmation on such an account is a *changed*
     * address, which gets `identity.verify-email-change` instead of the
     * sign-up wording, and `identity.email-changed` instead of the welcome
     * once it is confirmed.
     */
    public function hasConfirmedAnAddressBefore(): bool
    {
        // Read off the raw attributes: an instance built in memory without the
        // column (`new User`, a test's `actingAs()`) answers "no" instead of
        // tripping `Model::shouldBeStrict()`.
        return ($this->getAttributes()['email_first_verified_at'] ?? null) !== null;
    }

    /**
     * The one place an address change ends the undeliverable state (#529,
     * U4): the profile form, `SetAccountEmail`, `UpdateUserAccount`, the
     * console and any future writer all go through `save()`. A save that sets
     * the mark itself keeps it, and a change of case only is the same address
     * (U6), so it keeps the mark too. `saveQuietly()` and mass updates bypass
     * the hook; no writer of `email` uses them. Silent on purpose: the change
     * is announced by `UserProfileUpdated`, not by a Cleared event.
     *
     * The same hook stamps `email_first_verified_at` (#648) the first time a
     * save writes a non-null `email_verified_at`, with that confirmation's
     * own time, on create as on update: Fortify's `markEmailAsVerified()`,
     * the console marking a new address verified, social and console-SSO
     * sign-ups, the seeders. It is never moved afterwards. `ImportAccount`
     * writes `email_verified_at` with `saveQuietly()`, which skips this hook,
     * so it stamps the column itself.
     */
    protected static function booted(): void
    {
        static::saving(static function (User $user): void {
            if ($user->isDirty('email_verified_at') && $user->email_verified_at !== null && ! $user->hasConfirmedAnAddressBefore()) {
                $user->email_first_verified_at = $user->email_verified_at;
            }

            if (! $user->exists || ! $user->isDirty('email') || $user->isDirty('email_undeliverable_at')) {
                return;
            }

            if (mb_strtolower((string) $user->email) === mb_strtolower((string) $user->getOriginal('email'))) {
                return;
            }

            $user->email_undeliverable_at = null;
            $user->email_undeliverable_reason = null;
        });
    }

    /**
     * ADR-0048 point 5: Laravel keeps generating and validating the signed
     * link (`URL::temporarySignedRoute('verification.verify', ...)`
     * unchanged); Messaging delivers it, branded and logged, instead of
     * Laravel's stock verification notification. Resolved per call —
     * `AuthMailer` is not injected here, this method is not constructor
     * context.
     */
    public function sendEmailVerificationNotification(): void
    {
        // #529 (U3): nothing is sent to an address known not to arrive.
        if ($this->isEmailUndeliverable()) {
            return;
        }

        app(AuthMailer::class)->sendVerification($this);
    }

    /**
     * ADR-0048 point 5: same substitution for the password-reset link —
     * Fortify's password broker still generates and hashes `$token`, only
     * delivery moves to Messaging.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        app(AuthMailer::class)->sendPasswordReset($this, $token);
    }
}
