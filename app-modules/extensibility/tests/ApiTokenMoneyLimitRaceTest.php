<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Platform\Money\MoneyActor;
use Konventix\Platform\Money\MoneyLimit;
use Konventix\Platform\Money\MoneyLimitExceeded;
use Konventix\Platform\Money\MoneyMovement;
use Konventix\Platform\Money\MoneyMovementUnclear;

/**
 * #743: two reservations racing for the last of a limit, on two real database
 * sessions (the pattern of `TicketLockRaceTest`). A second PDO handle reserves
 * inside a transaction it has not committed, so it holds the token row lock;
 * the test's own connection then asks, with a short `lock_timeout`. Waiting is
 * the proof: a check that did not take the lock would read an empty ledger and
 * pass. After the other side commits, the same ask is refused.
 *
 * Every row here commits (the other session sees only committed rows), so the
 * wrapping transaction goes and the next test re-migrates, as in the admission
 * test. Helpers prefixed `moneyRace*`.
 */
const MONEY_RACE_CONNECTION = 'money_limit_race';

beforeEach(function (): void {
    DB::rollBack();

    config(['database.connections.'.MONEY_RACE_CONNECTION => config('database.connections.'.config('database.default'))]);
    $this->moneyRaceMain = config('database.default');
});

afterEach(function (): void {
    DB::setDefaultConnection($this->moneyRaceMain);
    DB::statement('SET lock_timeout = 0');

    $race = DB::connection(MONEY_RACE_CONNECTION);

    while ($race->transactionLevel() > 0) {
        $race->rollBack();
    }

    DB::purge(MONEY_RACE_CONNECTION);
    RefreshDatabaseState::$migrated = false;
});

function moneyRaceMovement(ApiToken $token, int $cents, string $key): MoneyMovement
{
    return new MoneyMovement(MoneyActor::token($token->id), $cents, 'EUR', 'commerce.refund', 'order', 'order-1', $key);
}

/** Reserves on the second connection and leaves its transaction open, holding the token row lock. */
function moneyRaceReserveInFlight(MoneyMovement $movement, string $main): void
{
    DB::connection(MONEY_RACE_CONNECTION)->beginTransaction();
    DB::setDefaultConnection(MONEY_RACE_CONNECTION);

    try {
        app(MoneyLimit::class)->reserve($movement);
    } finally {
        DB::setDefaultConnection($main);
    }
}

it('makes a second reservation for the last of the limit wait, and then refuses it (other key)', function (): void {
    $token = ApiToken::factory()->create(['money_limit_cents' => 10000]);

    moneyRaceReserveInFlight(moneyRaceMovement($token, 10000, 'a'), $this->moneyRaceMain);

    DB::statement("SET lock_timeout = '400ms'");
    expect(fn () => app(MoneyLimit::class)->reserve(moneyRaceMovement($token, 10000, 'b')))->toThrow(QueryException::class);
    DB::statement('SET lock_timeout = 0');

    DB::connection(MONEY_RACE_CONNECTION)->commit();

    expect(fn () => app(MoneyLimit::class)->reserve(moneyRaceMovement($token, 10000, 'b')))->toThrow(MoneyLimitExceeded::class)
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(1);
});

it('makes a second reservation of the same key wait, and then refuses it as unclear instead of passing it free', function (): void {
    $token = ApiToken::factory()->create(['money_limit_cents' => 10000]);

    moneyRaceReserveInFlight(moneyRaceMovement($token, 1000, 'same'), $this->moneyRaceMain);

    DB::statement("SET lock_timeout = '400ms'");
    expect(fn () => app(MoneyLimit::class)->reserve(moneyRaceMovement($token, 1000, 'same')))->toThrow(QueryException::class);
    DB::statement('SET lock_timeout = 0');

    DB::connection(MONEY_RACE_CONNECTION)->commit();

    // Plenty of limit is left: it is the key, not the limit, that stops it.
    expect(fn () => app(MoneyLimit::class)->reserve(moneyRaceMovement($token, 1000, 'same')))->toThrow(MoneyMovementUnclear::class)
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(1);
});
