<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Support\Header;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;

/**
 * #486: the entrant desk finds a person by account e-mail as well as by name.
 * Competition holds no e-mail; the ids come from the user directory and join
 * the search through `$alsoUserIds`, with the eligibility filter untouched.
 */
function peopleSearchMember(string $brandId, string $email): User
{
    $user = User::factory()->create(['email' => $email]);

    (new BrandMembership(['user_id' => $user->getKey(), 'first_seen_at' => now()]))
        ->forceFill(['brand_id' => $brandId])
        ->save();

    return $user;
}

it('finds an eligible person by the account e-mail through the extra ids', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    $tina = peopleSearchMember($brand->id, 'tina@lan.test');
    competitionEligibleUser($eventId, $brand->id, (string) $tina->getKey());
    competitionParticipantName((string) $tina->getKey(), 'Tina T.', 'tina');

    // Not eligible, but the e-mail matches: never offered.
    $stranger = peopleSearchMember($brand->id, 'tina@lan.example');
    competitionParticipantName((string) $stranger->getKey(), 'Sven S.', 'sven');

    expect(ParticipantProfile::searchEligible($brand->id, $eventId, 'tina@lan', 10)->pluck('user_id')->all())->toBe([])
        ->and(ParticipantProfile::searchEligible($brand->id, $eventId, 'tina@lan', 10, [(string) $tina->getKey(), (string) $stranger->getKey()])
            ->pluck('user_id')->all())->toBe([(string) $tina->getKey()]);
});

it('finds an entrant on the desk by e-mail, and not an ineligible person', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    $competition = Competition::factory()->forEvent($eventId)->create();

    $tina = peopleSearchMember($brand->id, 'tina@lan.test');
    competitionEligibleUser($eventId, $brand->id, (string) $tina->getKey());
    competitionParticipantName((string) $tina->getKey(), 'Tina T.', 'tina');

    $stranger = peopleSearchMember($brand->id, 'tina@lan.example');
    competitionParticipantName((string) $stranger->getKey(), 'Sven S.', 'sven');

    [, $admin] = competitionOperator([
        'platform.access-admin',
        'competition.view-competitions',
        'competition.manage-entrants',
    ]);

    $url = 'http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/entrants?search=tina@lan';
    $first = $this->actingAs($admin)->get($url);

    $people = $this->actingAs($admin)->get($url, [
        Header::INERTIA => 'true',
        Header::VERSION => (string) $first->viewData('page')['version'],
        Header::PARTIAL_COMPONENT => 'admin/competitions/Entrants',
        Header::PARTIAL_ONLY => 'people',
    ]);

    $people->assertOk();

    expect($people->json('props.people'))->toBe([
        ['userId' => (string) $tina->getKey(), 'displayName' => 'Tina T.', 'username' => 'tina'],
    ]);
});

it('does not find a pseudonymous profile by its real account name, only by e-mail', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    $competition = Competition::factory()->forEvent($eventId)->create();

    $zelda = peopleSearchMember($brand->id, 'quiet@lan.test');
    $zelda->forceFill(['name' => 'Zelda Realname'])->save();
    competitionEligibleUser($eventId, $brand->id, (string) $zelda->getKey());
    competitionParticipantName((string) $zelda->getKey(), 'Pixel P.', 'pixel');

    [, $admin] = competitionOperator([
        'platform.access-admin',
        'competition.view-competitions',
        'competition.manage-entrants',
    ]);

    $search = function (string $term) use ($admin, $competition) {
        $url = 'http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/entrants?search='.$term;
        $first = $this->actingAs($admin)->get($url);

        return $this->actingAs($admin)->get($url, [
            Header::INERTIA => 'true',
            Header::VERSION => (string) $first->viewData('page')['version'],
            Header::PARTIAL_COMPONENT => 'admin/competitions/Entrants',
            Header::PARTIAL_ONLY => 'people',
        ])->json('props.people');
    };

    expect($search('Zelda'))->toBe([])
        ->and(array_column($search('QUIET@lan'), 'userId'))->toBe([(string) $zelda->getKey()]);
});
