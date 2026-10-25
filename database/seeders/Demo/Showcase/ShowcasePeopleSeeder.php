<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\DemoUserSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Konventix\Identity\Actions\UpdateOwnProfile;
use Konventix\Identity\Data\ProfileUpdateData;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;

/**
 * The showcase brand's people (D-DEMO-04): seven log-in personas
 * ({@see Persona}) sharing one generated password, and
 * {@see self::MEMBER_COUNT} bulk members whose password nobody knows.
 *
 * No factory and no Faker: the production image ships without either
 * (ADR-0049 §1), and staging is seeded from it. The bulk members' names come
 * from a fixed German list instead, deterministic per number, so a re-run
 * tops up exactly the missing ones.
 *
 * Each account is created under the clock at the moment it "joined"
 * ({@see ShowcaseClock}): member 001 is the oldest (about 900 days),
 * member 150 the newest (6 days); members 001-024 already existed during
 * the archived edition's sales, 001-126 during the concluded one's. The
 * personas joined 1000 days ago, Frieda two days ago (a fresh account).
 * Then each is enrolled like a first visit (`DemoUserSeeder::enrol()`:
 * membership, `UserRegistered`, `BrandMembershipProfileUpdated`), and its
 * profile switches are saved through Identity's `UpdateOwnProfile`, which
 * tells the read models (`UserProfileUpdated`).
 */
final class ShowcasePeopleSeeder
{
    public const int MEMBER_COUNT = 150;

    /** Bulk members: `demo-member-001@demo.konventix.invalid` … */
    public const string MEMBER_EMAIL_PREFIX = 'demo-member-';

    /** @var list<string> */
    private const array FIRST_NAMES = [
        'Lukas', 'Marie', 'Leon', 'Sophie', 'Finn', 'Emma', 'Jonas', 'Mia', 'Paul', 'Lea',
        'Felix', 'Lena', 'Noah', 'Laura', 'Elias', 'Sarah', 'Luis', 'Julia', 'Moritz', 'Lisa',
        'Henri', 'Nele', 'Jakob', 'Ida', 'Tim', 'Greta', 'Niklas', 'Mila', 'Jan', 'Lotta',
        'Tom', 'Paula', 'Mats', 'Johanna', 'Ole', 'Charlotte', 'Malte', 'Amelie', 'Lennart', 'Jana',
    ];

    /** @var list<string> */
    private const array LAST_NAMES = [
        'Müller', 'Schmidt', 'Schneider', 'Fischer', 'Weber', 'Meyer', 'Wagner', 'Becker', 'Schulz', 'Hoffmann',
        'Koch', 'Richter', 'Klein', 'Wolf', 'Schröder', 'Neumann', 'Schwarz', 'Braun', 'Zimmermann', 'Krüger',
        'Hartmann', 'Lange', 'Werner', 'Krause', 'Lehmann', 'Köhler', 'Peters', 'Möller', 'Jansen', 'Petersen', 'Brandt',
    ];

    public function __construct(
        private readonly DemoUserSeeder $users,
        private readonly ActionDispatcher $dispatcher,
    ) {}

    /**
     * The seven personas, created where missing, their roles assigned. A
     * run that creates personas generates a password for them; with
     * `$resetPassword` all seven get a new one. Run inside the brand.
     */
    public function personas(Brand $brand, ShowcaseClock $clock, bool $resetPassword): PersonaOutcome
    {
        $existing = User::query()
            ->whereIn('email', array_map(fn (Persona $persona): string => $persona->email(), Persona::cases()))
            ->get()
            ->keyBy('email');

        $missing = array_values(array_filter(Persona::cases(), fn (Persona $persona): bool => ! $existing->has($persona->email())));
        $password = $missing !== [] || $resetPassword ? Str::password(16, symbols: false) : null;
        $now = $clock->realNow();
        $accounts = [];

        foreach (Persona::cases() as $persona) {
            $account = $existing->get($persona->email());

            if ($account === null) {
                $joined = $persona === Persona::Frieda ? $now->subDays(2) : $now->subDays(1000);

                $account = $clock->at($joined, fn (): User => $this->createAccount(
                    $brand,
                    name: $persona->displayName(),
                    email: $persona->email(),
                    username: $persona->username(),
                    password: (string) $password,
                    visibility: $persona->profileVisibility(),
                    listedInAttendees: $persona->listedInAttendees(),
                    showSeatPublicly: $persona->showsSeatPublicly(),
                    tagline: $persona->tagline(),
                ));
            } elseif ($resetPassword) {
                $account->forceFill(['password' => (string) $password])->save();
            }

            $this->assignRole($brand, $persona, $account);

            $accounts[$persona->value] = $account;
        }

        $this->enrolMissing($brand, collect(array_values($accounts)), $now);

        return new PersonaOutcome(
            accounts: $accounts,
            created: $missing,
            password: $password,
            passwordPersonas: $resetPassword ? Persona::cases() : $missing,
        );
    }

    /**
     * The bulk members, created where missing; oldest first. Run inside the
     * brand.
     *
     * @return array{members: Collection<int, User>, created: int}
     */
    public function members(Brand $brand, ShowcaseClock $clock): array
    {
        $existing = User::query()
            ->where('email', 'like', self::MEMBER_EMAIL_PREFIX.'%@'.Persona::EMAIL_DOMAIN)
            ->get()
            ->keyBy('email');

        $unusablePassword = null;
        $now = $clock->realNow();
        $created = 0;
        $members = collect();

        foreach (range(1, self::MEMBER_COUNT) as $number) {
            $email = self::memberEmail($number);
            $member = $existing->get($email);

            if ($member === null) {
                // One hash per run, of a random string nobody ever sees:
                // the same unusable password, without 150 bcrypt rounds.
                $unusablePassword ??= Hash::make(Str::random(64));
                [$first, $last] = self::memberName($number);

                $member = $clock->at(
                    $now->subDays((self::MEMBER_COUNT - $number + 1) * 6),
                    fn (): User => $this->createAccount(
                        $brand,
                        name: "{$first} {$last}",
                        email: $email,
                        username: sprintf('demo-%s-%03d', Str::slug($first), $number),
                        password: $unusablePassword,
                        visibility: self::memberVisibility($number),
                        listedInAttendees: self::memberVisibility($number) !== ProfileVisibility::Internal,
                        showSeatPublicly: self::memberVisibility($number) === ProfileVisibility::Public,
                        tagline: null,
                    ),
                );
                $created++;
            }

            $members->push($member);
        }

        $this->enrolMissing($brand, $members, $now);

        return ['members' => $members, 'created' => $created];
    }

    public static function memberEmail(int $number): string
    {
        return sprintf('%s%03d@%s', self::MEMBER_EMAIL_PREFIX, $number, Persona::EMAIL_DOMAIN);
    }

    /**
     * A member's first and last name, the same for the same number on
     * every run.
     *
     * @return array{string, string}
     */
    public static function memberName(int $number): array
    {
        $index = $number - 1;

        return [
            self::FIRST_NAMES[$index % count(self::FIRST_NAMES)],
            self::LAST_NAMES[($index * 7 + intdiv($index, count(self::FIRST_NAMES))) % count(self::LAST_NAMES)],
        ];
    }

    /**
     * A third public (listed, named on seat plans), a third visible to
     * fellow attendees (listed), a third members-only (the default).
     */
    public static function memberVisibility(int $number): ProfileVisibility
    {
        return match ($number % 3) {
            0 => ProfileVisibility::Public,
            2 => ProfileVisibility::Event,
            default => ProfileVisibility::Internal,
        };
    }

    /**
     * An account built the way signup builds one (`CreateNewUser`), verified,
     * enrolled on the brand, its profile switches saved. Runs under the
     * clock at the moment the account joined.
     */
    private function createAccount(
        Brand $brand,
        string $name,
        string $email,
        string $username,
        string $password,
        ProfileVisibility $visibility,
        bool $listedInAttendees,
        bool $showSeatPublicly,
        ?string $tagline,
    ): User {
        $account = new User([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'username' => $username,
            'locale' => null,
            'timezone' => null,
        ]);
        $account->forceFill([
            'email_verified_at' => now(),
            'state' => AccountState::Active,
        ])->save();
        $account->refresh();

        $this->users->enrol($brand, $account, CarbonImmutable::now());

        if ($visibility !== ProfileVisibility::Internal || $listedInAttendees || $showSeatPublicly || $tagline !== null) {
            /** @var User $account */
            $account = $this->dispatcher->as(Actor::system('identity:showcase-seed'))->dispatch(
                UpdateOwnProfile::class,
                $account,
                new ProfileUpdateData(
                    name: $account->name,
                    email: $account->email,
                    username: $account->username,
                    tagline: $tagline,
                    statusEmoji: null,
                    socialLinks: null,
                    visibility: $visibility->value,
                    timezone: null,
                    listedInAttendees: $listedInAttendees,
                    showSeatPublicly: $showSeatPublicly,
                    locale: null,
                ),
            );
        }

        return $account;
    }

    /**
     * Accounts of an earlier run that have no membership on this brand (a
     * brand re-created after its predecessor was deleted) are enrolled again.
     *
     * @param  Collection<int, User>  $accounts
     */
    private function enrolMissing(Brand $brand, Collection $accounts, CarbonImmutable $now): void
    {
        $enrolled = BrandMembership::query()->whereIn('user_id', $accounts->map(fn (User $account): string => (string) $account->getKey())->all())->pluck('user_id')->all();

        $accounts
            ->reject(fn (User $account): bool => in_array($account->getKey(), $enrolled, true))
            ->each(fn (User $account) => $this->users->enrol($brand, $account, $now));
    }

    private function assignRole(Brand $brand, Persona $persona, User $account): void
    {
        $roleName = $persona->roleName();

        if ($roleName === null) {
            return;
        }

        $role = Role::query()->where('brand_id', $brand->getKey())->where('name', $roleName)->first();

        if ($role === null) {
            return;
        }

        $this->dispatcher->as(Actor::system('platform:showcase-seed'))
            ->dispatch(AssignRoleToUser::class, $role, $account->getKey());
    }
}
