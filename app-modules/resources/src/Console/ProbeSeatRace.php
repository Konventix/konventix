<?php

declare(strict_types=1);

namespace Konventix\Resources\Console;

use Illuminate\Console\Command;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Environment\DeploymentEnvironment;
use Konventix\Platform\Seating\RowHoldRequest;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Actions\HoldRowForRegistration;
use Konventix\Resources\Actions\ReleaseResourceBooking;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;
use PDOException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Proves, by actually racing processes, that N parallel picks of one place
 * end with exactly one confirmed booking — the property the seat picker
 * rests on (ADR-0020's exclusion constraint, seating design §7.3).
 *
 * Why a command and not a Pest test alone: Pest runs single-threaded inside
 * one transaction and can never have two picks contend; real contention
 * needs real processes on their own connections. It is also the shape an
 * operator can point at the dev cluster by hand. The pattern is
 * `commerce:probe-invoice-numbering`, and `SeatRaceProbeTest` runs it in CI.
 *
 * The probe writes real claim and booking rows for the place it is given —
 * that is the point — so it refuses production (ADR-0053) and, unless
 * `--keep`, releases the winner's booking and closes its claims afterwards.
 */
final class ProbeSeatRace extends Command
{
    private const float WORKER_TIMEOUT_SECONDS = 60.0;

    protected $signature = 'resources:probe-seat-race
        {place? : ULID of a published place (resources row) the workers race for}
        {--row= : ULID of a seat row: race row tickets for the whole row against single picks of its places (ADR-0090)}
        {--workers=4 : Child processes picking in parallel (with --row: row takers)}
        {--singles=2 : With --row: child processes picking one place of the row each}
        {--timeout= : Seconds a child may run before the probe gives up on it (default 60)}
        {--keep : Leave the winner\'s booking and the probe claims in place}
        {--worker : Internal — run as one child}
        {--claim= : Internal — the claim the child picks with}
        {--registration= : Internal — the registration a row-taking child holds for}
        {--at= : Internal — the Unix time (float) a child starts at}';

    protected $description = 'Prove that parallel picks of one place, or row tickets racing singles for one row, have exactly one winner — writes real rows, never run on production (Resources).';

    public function handle(DeploymentEnvironment $environment): int
    {
        if ($environment->isProduction()) {
            $this->components->error('Refusing to run on production: the probe books a real place (ADR-0053).');

            return self::FAILURE;
        }

        $rowId = $this->option('row');

        if (is_string($rowId) && $rowId !== '') {
            return $this->option('worker')
                ? $this->runAsRowWorker($rowId)
                : $this->runRowRace($rowId, max(1, (int) $this->option('workers')), max(0, (int) $this->option('singles')));
        }

        $placeId = (string) $this->argument('place');

        if ($placeId === '') {
            $this->components->error('Pass a place ULID, or --row=<seat row ULID>.');

            return self::FAILURE;
        }

        if ($this->option('worker')) {
            return $this->runAsWorker($placeId, (string) $this->option('claim'));
        }

        return $this->runAsParent($placeId, max(1, (int) $this->option('workers')));
    }

    /**
     * One child: one pick, one word on stdout — `won` or `lost` — which the
     * parent parses. Nothing else is printed. Each child is its own process
     * and so builds its own system actor, `resources:probe-seat-race`.
     */
    private function runAsWorker(string $placeId, string $claimId): int
    {
        $claim = ResourceClaim::withoutBrandScope()->whereKey($claimId)->firstOrFail();
        $this->waitForStart();

        try {
            app(ActionDispatcher::class)->as(Actor::system('resources:probe-seat-race'))->dispatch(
                AssignPlacesToRegistration::class,
                $claim,
                [$placeId],
                AssignPlacesToRegistration::ACTOR_OPERATOR,
                null,
            );
            $this->output->writeln('won');
        } catch (ValidationException) {
            $this->output->writeln('lost');
        }

        return self::SUCCESS;
    }

    private function runAsParent(string $placeId, int $workers): int
    {
        $place = Resource::withoutBrandScope()
            ->select('resources.*', 'resource_plans.event_id as plan_event_id', 'resource_plans.published_at as plan_published_at')
            ->join('resource_plans', 'resource_plans.id', '=', 'resources.plan_id')
            ->whereKey($placeId)
            ->first();

        if ($place === null || $place->getAttribute('plan_published_at') === null) {
            $this->components->error(sprintf('No published place [%s]. Pass the ULID of a resources row on a published plan.', $placeId));

            return self::FAILURE;
        }

        $eventId = (string) $place->getAttribute('plan_event_id');
        $claimIds = $this->createClaims($place, $eventId, $workers);

        $this->components->info(sprintf('Racing %d worker(s) for place %s (%s) of event %s.', $workers, $place->ref ?? $place->label, $placeId, $eventId));

        $timeout = (float) ($this->option('timeout') ?: self::WORKER_TIMEOUT_SECONDS);
        [$results, $failures] = $this->runWorkers($placeId, $claimIds, $timeout);

        $won = count(array_filter($results, fn (string $result): bool => $result === 'won'));
        $lost = count(array_filter($results, fn (string $result): bool => $result === 'lost'));
        $confirmed = ResourceBooking::withoutBrandScope()
            ->where('resource_id', $placeId)
            ->whereIn('claim_id', $claimIds)
            ->where('state', BookingState::Confirmed->value)
            ->count();
        $placed = ResourceClaim::withoutBrandScope()->whereIn('id', $claimIds)->where('state', ClaimState::Placed->value)->count();

        foreach ([
            sprintf('%d worker(s) exited 0', $workers) => $failures === [],
            'exactly one winner' => $won === 1,
            sprintf('%d loser(s)', $workers - 1) => $lost === $workers - 1,
            'one confirmed booking on the place' => $confirmed === 1,
            'one claim placed' => $placed === 1,
        ] as $label => $held) {
            $this->components->twoColumnDetail($label, $held ? '<fg=green>ok</>' : '<fg=red>FAILED</>');
        }

        foreach ($failures as $failure) {
            $this->components->error($failure);
        }

        if (! $this->option('keep')) {
            $this->cleanUp($placeId, $claimIds);
        }

        return ($failures === [] && $won === 1 && $lost === $workers - 1 && $confirmed === 1 && $placed === 1)
            ? self::SUCCESS
            : self::FAILURE;
    }

    /**
     * One row taker: the checkout's row hold for a fictitious registration,
     * narrowed to the probed row, inside a transaction of its own as the
     * submission's is — so the row lock and the held places stay uncommitted
     * for a moment (100 ms) while the singles race them. One word on stdout:
     * `won`, `lost`, or `deadlock` when the database aborted the attempt
     * (design §6.3 — the buyer would be asked to try again).
     */
    private function runAsRowWorker(string $rowId): int
    {
        $row = SeatRow::withoutBrandScope()->whereKey($rowId)->firstOrFail();

        /** @var list<string> $categories */
        $categories = array_values(Resource::withoutBrandScope()
            ->where('seat_row_id', $row->id)
            ->distinct()
            ->pluck('resource_type_id')
            ->all());

        $request = new RowHoldRequest(
            brandId: $row->brand_id,
            eventId: $row->event_id,
            registrationId: (string) $this->option('registration'),
            registrantUserId: null,
            resourceTypeIds: $categories,
            minSeats: $row->seat_count,
            maxSeats: $row->seat_count,
        );

        $this->waitForStart();

        try {
            $result = DB::transaction(function () use ($request, $rowId): mixed {
                $result = app(ActionDispatcher::class)
                    ->as(Actor::system('resources:probe-seat-race'))
                    ->dispatch(HoldRowForRegistration::class, $request, $rowId);

                usleep(100_000);

                return $result;
            });
            $this->output->writeln($result === null ? 'lost' : 'won');
        } catch (PDOException $exception) {
            if (! self::isDeadlock($exception)) {
                throw $exception;
            }

            $this->output->writeln('deadlock');
        }

        return self::SUCCESS;
    }

    private static function isDeadlock(PDOException $exception): bool
    {
        return $exception instanceof DeadlockException
            || in_array((string) $exception->getCode(), ['40P01', '40001'], true)
            || str_contains($exception->getMessage(), 'deadlock detected');
    }

    /**
     * Row tickets against single picks for one row (ADR-0090 point 5,
     * design §6.6): `$workers` row takers and `$singles` single picks, each
     * single on its own place of the row, started at the same instant. The
     * row must be empty to begin with. Holds when there is **exactly one row
     * winner with every place and no single winner, or no row winner at
     * all**; no place is ever booked twice, no row claim holds part of the
     * row, and the claims match their bookings.
     */
    private function runRowRace(string $rowId, int $workers, int $singles): int
    {
        $row = SeatRow::withoutBrandScope()
            ->select('resource_seat_rows.*', 'resource_plans.published_at as plan_published_at')
            ->join('resource_plans', 'resource_plans.id', '=', 'resource_seat_rows.plan_id')
            ->where('resource_seat_rows.id', $rowId)
            ->first();

        if ($row === null || $row->getAttribute('plan_published_at') === null) {
            $this->components->error(sprintf('No seat row [%s] on a published plan. Pass the ULID of a resource_seat_rows row.', $rowId));

            return self::FAILURE;
        }

        $members = Resource::withoutBrandScope()->where('seat_row_id', $row->id)->orderBy('id')->get();
        $memberIds = array_values(array_map('strval', $members->modelKeys()));

        if (count($memberIds) < 2 || ResourceBooking::withoutBrandScope()->whereIn('resource_id', $memberIds)->whereIn('state', BookingState::occupyingValues())->exists()) {
            $this->components->error(sprintf('Seat row [%s] has fewer than two places or is not empty; the probe races for an empty row.', $rowId));

            return self::FAILURE;
        }

        $registrationIds = [];

        for ($i = 0; $i < $workers; $i++) {
            $registrationIds[] = (string) Str::ulid();
        }

        $singleClaims = [];

        for ($k = 0; $k < $singles; $k++) {
            // Spread over the row, so the singles hit different places.
            $place = $members[(int) floor(($k + 1) * count($memberIds) / ($singles + 1)) % count($memberIds)];
            $singleClaims[$this->createClaims($place, $row->event_id, 1)[0]] = $place->id;
        }

        $this->components->info(sprintf(
            'Racing %d row taker(s) and %d single pick(s) for row %s (%s, %d places) of event %s.',
            $workers,
            $singles,
            $row->label,
            $row->id,
            count($memberIds),
            $row->event_id,
        ));

        // The same instant for every child, each shifted by up to 80 ms: a
        // single pick is less work than a row hold and would otherwise win
        // every time, so the jitter lets either side be first.
        $at = (float) $this->startInstant($workers + $singles);
        $jittered = static fn (): string => sprintf('%.6F', $at + random_int(0, 80) / 1000);
        $arguments = [];

        foreach ($registrationIds as $registrationId) {
            $arguments[] = ['--row='.$row->id, '--worker', '--registration='.$registrationId, '--at='.$jittered()];
        }

        foreach ($singleClaims as $claimId => $placeId) {
            $arguments[] = [$placeId, '--worker', '--claim='.$claimId, '--at='.$jittered()];
        }

        $timeout = (float) ($this->option('timeout') ?: self::WORKER_TIMEOUT_SECONDS);
        [$results, $failures] = $this->runCommands($arguments, $timeout);

        $rowResults = array_values(array_filter($results, static fn (int $index): bool => $index < $workers, ARRAY_FILTER_USE_KEY));
        $singleResults = array_values(array_filter($results, static fn (int $index): bool => $index >= $workers, ARRAY_FILTER_USE_KEY));
        $rowWins = count(array_keys($rowResults, 'won', true));
        $deadlocks = count(array_keys($rowResults, 'deadlock', true));
        $singleWins = count(array_keys($singleResults, 'won', true));

        $rowClaims = ResourceClaim::withoutBrandScope()->whereIn('registration_id', $registrationIds)->get();
        $occupying = ResourceBooking::withoutBrandScope()
            ->whereIn('resource_id', $memberIds)
            ->whereIn('state', BookingState::occupyingValues())
            ->get();
        $rowBookings = $occupying->whereIn('claim_id', $rowClaims->modelKeys());
        $singleBookings = $occupying->whereIn('claim_id', array_keys($singleClaims));
        $perPlace = array_count_values($occupying->pluck('resource_id')->all());
        $winner = $rowClaims->first();

        $checks = [
            sprintf('%d worker(s) exited 0', $workers + $singles) => $failures === [],
            sprintf('%d row taker(s) answered', $workers) => count($rowResults) === $workers,
            'at most one row winner' => $rowWins <= 1,
            $rowWins === 1 ? 'the row winner holds every place, no single winner' : 'no row winner holds a place' => $rowWins === 1
                ? $rowBookings->count() === count($memberIds) && $singleBookings->isEmpty()
                : $rowBookings->isEmpty(),
            'no place booked twice' => $perPlace === [] || max($perPlace) === 1,
            'no partial row' => in_array($rowBookings->count(), [0, count($memberIds)], true),
            'claims match bookings' => $rowClaims->count() === $rowWins
                && ($winner === null || ($winner->state === ClaimState::Placed && $winner->seat_row_id === $row->id && $winner->quantity === count($memberIds)))
                && $singleBookings->count() === $singleWins,
        ];

        foreach ($checks as $label => $held) {
            $this->components->twoColumnDetail($label, $held ? '<fg=green>ok</>' : '<fg=red>FAILED</>');
        }

        $this->components->info(sprintf(
            'Row winner: %s; single winners: %d; row takers lost: %d; deadlocks: %d.',
            $rowWins === 1 ? 'yes' : 'no',
            $singleWins,
            count(array_keys($rowResults, 'lost', true)),
            $deadlocks,
        ));

        foreach ($failures as $failure) {
            $this->components->error($failure);
        }

        if (! $this->option('keep')) {
            $this->cleanUpRow($memberIds, [...$rowClaims->modelKeys(), ...array_keys($singleClaims)]);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Gives every place the probe's claims took back and closes the claims,
     * through `ReleaseResourceBooking` like `cleanUp()`.
     *
     * @param  list<string>  $placeIds
     * @param  list<string>  $claimIds
     */
    private function cleanUpRow(array $placeIds, array $claimIds): void
    {
        $system = app(ActionDispatcher::class)->as(Actor::system('resources:probe-seat-race'));

        foreach (ResourceBooking::withoutBrandScope()
            ->whereIn('resource_id', $placeIds)
            ->whereIn('claim_id', $claimIds)
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('id')
            ->get() as $booking) {
            $system->dispatch(ReleaseResourceBooking::class, $booking, BookingState::Released, 'operator_released');
        }

        ResourceClaim::withoutBrandScope()
            ->whereIn('id', $claimIds)
            ->update(['state' => ClaimState::Released->value]);

        $this->components->info('Cleaned up: the probe\'s bookings released, its claims closed (pass --keep to inspect them instead).');
    }

    /**
     * One `assign`-mode claim per worker on fictitious registrations, all
     * eligible for the place's category. Committed before the children
     * start: the parent runs outside any transaction.
     *
     * @return list<string>
     */
    private function createClaims(Resource $place, string $eventId, int $workers): array
    {
        $ids = [];

        for ($i = 0; $i < $workers; $i++) {
            $claim = new ResourceClaim([
                'event_id' => $eventId,
                'registration_id' => (string) Str::ulid(),
                'registrant_user_id' => null,
                'amendment_id' => null,
                'resource_type_ids' => [$place->resource_type_id],
                'seating_mode' => SeatingMode::Assign,
                'quantity' => 1,
                'state' => ClaimState::Unplaced,
            ]);
            $claim->forceFill(['brand_id' => $place->brand_id])->save();

            $ids[] = $claim->id;
        }

        return $ids;
    }

    /**
     * Starts every child at once — they have to overlap for the probe to
     * mean anything — with this process's own database configuration as
     * explicit environment (a child reading `.env` under the test runner
     * would probe the dev database and prove nothing). A child that hangs is
     * reported, not thrown: a lock nobody released is exactly what this
     * probe hunts.
     *
     * @param  list<string>  $claimIds
     * @return array{0: array<int, string>, 1: list<string>}
     */
    private function runWorkers(string $placeId, array $claimIds, float $timeout): array
    {
        $at = $this->startInstant(count($claimIds));

        return $this->runCommands(array_map(
            static fn (string $claimId): array => [$placeId, '--worker', '--claim='.$claimId, '--at='.$at],
            $claimIds,
        ), $timeout);
    }

    /**
     * Every child waits for the same instant (`--at`), a moment after the
     * last one was spawned: booting the framework takes long enough that
     * children started one after another would otherwise rarely overlap.
     */
    private function startInstant(int $children): string
    {
        return sprintf('%.6F', microtime(true) + 1.5 + 0.15 * $children);
    }

    private function waitForStart(): void
    {
        $at = (float) $this->option('at');
        $wait = $at - microtime(true);

        if ($wait > 0) {
            usleep((int) min(10_000_000, $wait * 1_000_000));
        }
    }

    /**
     * @param  list<list<string>>  $arguments  per child, after the command name
     * @return array{0: array<int, string>, 1: list<string>} results keyed by the child's position
     */
    private function runCommands(array $arguments, float $timeout): array
    {
        $environment = $this->childEnvironment();

        /** @var list<Process> $processes */
        $processes = [];

        foreach ($arguments as $childArguments) {
            $process = new Process([
                PHP_BINARY,
                base_path('artisan'),
                'resources:probe-seat-race',
                ...$childArguments,
            ], base_path(), $environment, null, $timeout);

            $process->start();

            $processes[] = $process;
        }

        $results = [];
        $failures = [];

        foreach ($processes as $worker => $process) {
            try {
                $process->wait();
            } catch (ProcessTimedOutException) {
                $failures[] = sprintf('Worker %d timed out after %ss', $worker, $timeout);

                continue;
            }

            if (! $process->isSuccessful()) {
                $failures[] = sprintf(
                    'Worker %d exited %s: %s',
                    $worker,
                    var_export($process->getExitCode(), true),
                    trim($process->getErrorOutput().' '.$process->getOutput()),
                );

                continue;
            }

            $results[$worker] = trim($process->getOutput());
        }

        return [$results, $failures];
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $connection = (string) config('database.default');

        /** @var array<string, mixed> $settings */
        $settings = (array) config('database.connections.'.$connection);

        return [
            'APP_ENV' => (string) config('app.env'),
            'DB_CONNECTION' => $connection,
            // Blank rather than absent: an inherited DB_URL would outrank
            // every setting below (ConfigurationUrlParser wins over the parts).
            'DB_URL' => '',
            'DB_HOST' => (string) ($settings['host'] ?? ''),
            'DB_PORT' => (string) ($settings['port'] ?? ''),
            'DB_DATABASE' => (string) ($settings['database'] ?? ''),
            'DB_USERNAME' => (string) ($settings['username'] ?? ''),
            'DB_PASSWORD' => (string) ($settings['password'] ?? ''),
        ];
    }

    /**
     * Gives the place back and closes the probe claims, so a dev plan is not
     * left with a phantom occupant. Through `ReleaseResourceBooking`, dispatched as
     * `resources:probe-seat-race` — never a direct write to `resource_bookings`.
     *
     * @param  list<string>  $claimIds
     */
    private function cleanUp(string $placeId, array $claimIds): void
    {
        $bookings = ResourceBooking::withoutBrandScope()
            ->where('resource_id', $placeId)
            ->whereIn('claim_id', $claimIds)
            ->whereIn('state', BookingState::occupyingValues())
            ->get();

        $system = app(ActionDispatcher::class)->as(Actor::system('resources:probe-seat-race'));

        foreach ($bookings as $booking) {
            $system->dispatch(ReleaseResourceBooking::class, $booking, BookingState::Released, 'operator_released');
        }

        ResourceClaim::withoutBrandScope()
            ->whereIn('id', $claimIds)
            ->update(['state' => ClaimState::Released->value]);

        $this->components->info('Cleaned up: winner booking released, probe claims closed (pass --keep to inspect them instead).');
    }
}
