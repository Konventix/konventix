<?php

declare(strict_types=1);

namespace Konventix\Identity\Accounts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Data\AccountPreferencesData;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\ConsoleOidcRoleGrant;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\SessionRepository;
use Throwable;

/**
 * Which accounts the cleanup of never-confirmed sign-ups may remove, and why
 * every other one stays (#771, D-BOT-05).
 *
 * An account is a *candidate* when it is active, was never merged, never had
 * an address confirmed (neither now nor before an address change, #648) and
 * is older than the configured number of days. A candidate is *deletable*
 * only when it holds nothing: `keepReasons()` returns an empty list. Every
 * reason is a short code naming a kind of row, never a value, so a report
 * built from it carries no personal data.
 *
 * The footprint outside Identity is not read from foreign tables (ADR-0004).
 * Every module that holds a person already answers "what do you hold about
 * this account" for the data export (`GdprHandler::exportFor`), and that
 * answer is complete by the rule that guards the export. A key with content
 * is a reason to keep, so a module that starts holding something new keeps
 * its accounts out of the cleanup without anyone having to remember it. What a
 * fresh sign-up holds by itself (the projections of the profile, the
 * verification mail, the signed agreement) is the one short `BASELINE` below;
 * a test registers a real account and fails when a module adds to it.
 *
 * Doubt keeps the account: a handler that fails to answer is a reason too.
 */
final class UnconfirmedAccounts
{
    /**
     * What a fresh, untouched sign-up holds in other modules, by module and
     * export key. Anything else in an export, in any module, keeps the
     * account. Two keys are handled apart: in `messaging.messages` only the
     * mails the sign-up itself causes (`identity.*` templates) are baseline,
     * and in `community.memberships` only the plain projection Community
     * writes for every account on a brand with Community on (no avatar, no
     * banner, never hidden). The production dry run of 2026-11-11 kept every
     * bot account because of that projection: the test had faked the queue
     * the projection runs on.
     *
     * @var array<string, list<string>>
     */
    private const array BASELINE = [
        'community' => ['profile'],
        'content' => ['display_name', 'username'],
        'messaging' => ['recipient', 'bounces'],
        'staffing' => ['profile'],
        // The agreement to the brand's required policies, signed at sign-up.
        'compliance' => ['consents'],
    ];

    public function __construct(
        private readonly GdprHandlerRegistry $registry,
        private readonly SessionRepository $sessions,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('identity.unconfirmed_cleanup.enabled', false);
    }

    public static function days(): int
    {
        return max(1, (int) config('identity.unconfirmed_cleanup.days', 7));
    }

    public static function maxPerRun(): int
    {
        return max(1, (int) config('identity.unconfirmed_cleanup.max_per_run', 200));
    }

    /**
     * @return Builder<User>
     */
    public function candidates(int $days): Builder
    {
        return User::query()
            ->where('state', AccountState::Active->value)
            ->whereNull('merged_into_user_id')
            ->whereNull('email_verified_at')
            ->whereNull('email_first_verified_at')
            ->where('created_at', '<=', Carbon::now()->subDays($days));
    }

    public function isCandidate(User $user, int $days): bool
    {
        return $this->candidates($days)->whereKey($user->getKey())->exists();
    }

    /**
     * Why this account stays, as codes; an empty list means it holds nothing.
     *
     * @return list<string>
     */
    public function keepReasons(User $user): array
    {
        $reasons = [...$this->identityReasons($user)];

        $subject = SubjectRef::forUser((string) $user->getKey());

        foreach ($this->registry->all() as $module => $handler) {
            if ($module === 'identity') {
                continue;
            }

            try {
                $export = $handler->exportFor($subject);
            } catch (Throwable) {
                $reasons[] = $module.'.unreadable';

                continue;
            }

            foreach ($export as $key => $value) {
                if (in_array((string) $key, self::BASELINE[$module] ?? [], true)) {
                    continue;
                }

                if ($module === 'messaging' && $key === 'messages') {
                    $value = array_filter(
                        is_array($value) ? $value : [],
                        static fn (mixed $message): bool => ! is_array($message)
                            || ! str_starts_with((string) ($message['template'] ?? ''), 'identity.'),
                    );
                }

                if ($module === 'community' && $key === 'memberships') {
                    $value = array_filter(
                        is_array($value) ? $value : [],
                        static fn (mixed $membership): bool => ! is_array($membership) || self::membershipHoldsSomething($membership),
                    );
                }

                if (self::holdsSomething($value)) {
                    $reasons[] = $module.'.'.$key;
                }
            }
        }

        return array_values(array_unique($reasons));
    }

    /**
     * A community membership beyond the plain projection: an avatar or banner
     * carried over, or a hidden profile (by the person or by a moderator;
     * doubt keeps the account).
     *
     * @param  array<array-key, mixed>  $membership
     */
    private static function membershipHoldsSomething(array $membership): bool
    {
        foreach (['avatar_url', 'banner_url', 'hidden_at', 'hidden_reason'] as $field) {
            if (self::holdsSomething($membership[$field] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Identity's own footprint: what the person did with the account itself.
     *
     * @return list<string>
     */
    private function identityReasons(User $user): array
    {
        $id = (string) $user->getKey();
        $reasons = [];

        // More than the one membership the sign-up made, or an image on it.
        $memberships = BrandMembership::withoutBrandScope()->where('user_id', $id)->get();

        if ($memberships->count() > 1) {
            $reasons[] = 'identity.brand-memberships';
        }

        if ($memberships->contains(fn (BrandMembership $m): bool => $m->avatar_media_id !== null || $m->banner_media_id !== null)) {
            $reasons[] = 'identity.membership-images';
        }

        if (SocialIdentity::query()->where('user_id', $id)->exists()) {
            $reasons[] = 'identity.social-identity';
        }

        if (Passkey::query()->where('user_id', $id)->exists()) {
            $reasons[] = 'identity.passkey';
        }

        if ($user->two_factor_confirmed_at !== null) {
            $reasons[] = 'identity.two-factor';
        }

        $modelType = $user->getMorphClass();

        if (DB::table('model_has_roles')->where('model_id', $id)->where('model_type', $modelType)->exists()
            || DB::table('model_has_permissions')->where('model_id', $id)->where('model_type', $modelType)->exists()
            || ConsoleOidcRoleGrant::query()->where('user_id', $id)->exists()) {
            $reasons[] = 'identity.role';
        }

        // Signed in right now, or asked to be remembered: somebody uses it.
        if ($user->remember_token !== null || $this->hasLiveSession($user)) {
            $reasons[] = 'identity.sign-in';
        }

        if ($this->profileTouched($user)) {
            $reasons[] = 'identity.profile';
        }

        return $reasons;
    }

    private function hasLiveSession(User $user): bool
    {
        try {
            return $this->sessions->available() && $this->sessions->activeFor($user) !== [];
        } catch (Throwable) {
            // Cannot tell: doubt keeps the account.
            return true;
        }
    }

    /** Anything the person chose about themselves, beyond what sign-up set. */
    private function profileTouched(User $user): bool
    {
        return ($user->tagline ?? '') !== ''
            || ($user->status_emoji ?? '') !== ''
            || ($user->social_links ?? []) !== []
            || $user->locale !== null
            || $user->timezone !== null
            || $user->profile_visibility !== ProfileVisibility::Internal
            || $user->listed_in_attendees
            || $user->show_seat_publicly
            || $user->preferences->toArray() !== (new AccountPreferencesData)->toArray();
    }

    /** A value holds something when any leaf of it is not empty. */
    private static function holdsSomething(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $inner) {
                if (self::holdsSomething($inner)) {
                    return true;
                }
            }

            return false;
        }

        return $value !== null && $value !== '' && $value !== false;
    }
}
