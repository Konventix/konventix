<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;

/**
 * `ExpressInterest::enteredTeamOf()` asks one query however large the field
 * (0.24.0 spec §4d): it used to load every entered team and ask each one
 * whether this person is on it.
 */
function expressInterestQueryCount(Competition $competition, string $userId): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    app(ExpressInterest::class)->handle($competition, $userId, null);

    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('reads the entered teams in a constant number of queries', function (): void {
    $brand = $this->withBrand();

    [$small] = competitionFieldWithRosters(1);
    [$large] = competitionFieldWithRosters(5);

    $smallCount = expressInterestQueryCount($small, competitionEligibleUser($small->event_id, $brand->id));
    $largeCount = expressInterestQueryCount($large, competitionEligibleUser($large->event_id, $brand->id));

    expect($largeCount)->toBe($smallCount);
});

it('still refuses somebody already on one of many entered rosters', function (): void {
    $brand = $this->withBrand();

    [$competition, $field, $members] = competitionFieldWithRosters(5);
    $memberOfFourth = $members[$field[3]->getKey()];
    competitionEligibleUser($competition->event_id, $brand->id, $memberOfFourth);

    app(ExpressInterest::class)->handle($competition, $memberOfFourth, null);
})->throws(CompetitionEntryException::class);
