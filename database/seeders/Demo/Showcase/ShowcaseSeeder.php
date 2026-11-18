<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Closure;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseAdmissionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseCompetitionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseFloorSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseOperationsSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseProgrammeSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseTicketingSlice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;

/**
 * The showcase brand "Konventix Demo" (`konventix:seed --showcase`, decision
 * log Round 19): one event per lifecycle stage, seven log-in personas and
 * 150 members, every module in real use, so a reader of a module
 * introduction can open the matching screen on staging and see real-looking
 * data. The command only parses options and prints; this is the
 * orchestration, the composition root's (ADR-0004).
 *
 * Safe on a real instance (D-DEMO-01, D-DEMO-06): it refuses production, it
 * touches only the brand with the slug `demo` (created here, or an existing
 * one on `--host`), the accounts it creates (`@demo.konventix.invalid`),
 * rows owned by that brand and per-subject rows of those accounts. It never
 * runs `db:seed`, never creates the dev operator, the `dev` brand or the dev
 * logins, never changes another brand or an operator-wide setting.
 *
 * A run, in order:
 *
 * 1. Refusals ({@see ShowcaseRefused}), before anything is written: the
 *    production environment, a scheduler alive on the instance
 *    ({@see ShowcaseSchedulerGuard}, D-DEMO-08), then the operator and the
 *    brand's host. `--reset` runs {@see self::reset()} first, which removes
 *    the brand and everything that belongs to it ({@see ShowcasePurge},
 *    D-DEMO-07), so this run seeds it from scratch.
 * 2. The foundation: brand, theme, modules, media and marks, venues
 *    ({@see ShowcaseBrandSeeder}); personas and members
 *    ({@see ShowcasePeopleSeeder}); then the live edition's roll-over and the
 *    missing events in their open states ({@see ShowcaseEventSeeder}).
 * 3. `setUp()` of every slice in {@see self::SLICES}.
 * 4. For each phase ({@see ShowcasePhase}), for each event created in this
 *    run, for each slice: `seed()` inside the brand, under the event's
 *    clock for the phase. `Close` is not a slice phase: between `Live` and
 *    `Aftermath` the orchestrator concludes, archives and cancels, because
 *    closing locks tickets and seats and closes chat rooms (D-DEMO-02).
 * 5. `finish()` of every slice, then one line with each slice's share of
 *    the run in seconds (setUp, phases and finish together), so a run on
 *    staging says where its time went.
 *
 * The queue runs `sync` for the run (staging caches its config and runs
 * Redis queues; a later phase reads projections a queued listener writes),
 * and the brand stays pinned across every synchronous job by the command's
 * `inBrand()`, which the context's `inBrand()` delegates to.
 */
final class ShowcaseSeeder
{
    /**
     * The wave-2 slices, in the order they run within every phase. This
     * list is the only shared registration; a slice changes its own file.
     *
     * @var list<class-string<ShowcaseSlice>>
     */
    public const array SLICES = [
        ShowcaseFloorSlice::class,
        ShowcaseTicketingSlice::class,
        ShowcaseAdmissionSlice::class,
        ShowcaseCompetitionSlice::class,
        ShowcaseProgrammeSlice::class,
        ShowcaseOperationsSlice::class,
    ];

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly ShowcaseBrandSeeder $brands,
        private readonly ShowcasePeopleSeeder $people,
        private readonly ShowcaseEventSeeder $events,
        private readonly ShowcaseSchedulerGuard $scheduler,
        private readonly ShowcasePurge $purge,
    ) {}

    /**
     * `--reset`: the same refusals as a run, then the showcase brand and
     * everything that belongs to it removed ({@see ShowcasePurge}). Null
     * when there is no demo brand yet; the run after it then seeds one as
     * `--showcase` would.
     *
     * @throws ShowcaseRefused
     */
    public function reset(ShowcaseOptions $options): ?ShowcasePurgeResult
    {
        $this->refuse($options);

        $operator = $this->brands->operator($options->operatorId);
        $brand = $this->brands->existing($operator, mb_strtolower(trim($options->host)));

        return $brand === null ? null : $this->purge->purge($brand);
    }

    /**
     * @param  Closure(Brand, Closure): mixed  $inBrand  pins the brand (and its team id) around a closure and returns its result
     * @param  Closure(string): void  $note  one line of console output
     *
     * @throws ShowcaseRefused
     */
    public function run(ShowcaseOptions $options, Closure $inBrand, Closure $note): ShowcaseReport
    {
        $this->refuse($options);

        $queue = config('queue.default');
        config(['queue.default' => 'sync']);

        try {
            return $this->seed($options, $inBrand, $note);
        } finally {
            config(['queue.default' => $queue]);
        }
    }

    /**
     * The refusals that do not need the operator: production (D-DEMO-05) and
     * a live scheduler (D-DEMO-08) unless `--ignore-scheduler`.
     *
     * @throws ShowcaseRefused
     */
    private function refuse(ShowcaseOptions $options): void
    {
        if (app()->environment('production')) {
            throw new ShowcaseRefused('The showcase seed refuses to run in production (D-DEMO-05).');
        }

        if (! $options->ignoreScheduler) {
            $this->scheduler->refuseWhileRunning();
        }
    }

    /**
     * @param  Closure(Brand, Closure): mixed  $inBrand
     * @param  Closure(string): void  $note
     */
    private function seed(ShowcaseOptions $options, Closure $inBrand, Closure $note): ShowcaseReport
    {
        $clock = new ShowcaseClock;
        $now = $clock->startedAt();
        $host = mb_strtolower(trim($options->host));

        $operator = $this->brands->operator($options->operatorId);
        $brand = $this->brands->existing($operator, $host);
        $brandCreated = $brand === null;
        $brand ??= $this->brands->create($operator, $host);

        $note($brandCreated ? "Created the brand {$brand->name} on {$host}." : "Found the brand {$brand->name} on {$host}.");

        $media = $inBrand($brand, fn (): array => $this->brands->configure($brand, $brandCreated));
        $venues = $inBrand($brand, fn () => $this->brands->venues($brand));
        $personas = $inBrand($brand, fn (): PersonaOutcome => $this->people->personas($brand, $clock, $options->resetPersonaPassword));
        $members = $inBrand($brand, fn (): array => $this->people->members($brand, $clock));

        $context = new ShowcaseContext(
            brand: $brand,
            operator: $operator,
            venues: $venues,
            personas: $personas->accounts,
            members: $members['members'],
            media: $media,
            dispatcher: $this->dispatcher,
            clock: $clock,
            pin: $inBrand,
            output: $note,
        );

        $concluded = $context->inBrand(fn (): array => $this->events->concludeEndedLiveEditions($clock));
        $created = $context->inBrand(fn (): array => $this->events->createMissing($context, $now));

        $this->runSlices($context, $created);

        return new ShowcaseReport(
            brand: $brand,
            url: $this->url($host),
            brandCreated: $brandCreated,
            events: $context->inBrand(fn (): array => array_values($this->events->all($now)->all())),
            createdEventSlugs: array_map(fn (ShowcaseEvent $event): string => $event->event->slug, $created),
            concludedEventSlugs: $concluded,
            createdPersonas: $personas->created,
            personaPassword: $personas->password,
            passwordPersonas: $personas->passwordPersonas,
            createdMembers: $members['created'],
        );
    }

    /**
     * @param  list<ShowcaseEvent>  $created
     */
    private function runSlices(ShowcaseContext $context, array $created): void
    {
        /** @var list<ShowcaseSlice> $slices */
        $slices = array_map(fn (string $slice): ShowcaseSlice => app($slice), self::SLICES);
        $seconds = array_fill(0, count($slices), 0.0);

        foreach ($slices as $index => $slice) {
            $seconds[$index] += $this->timed(fn () => $context->inBrand(fn () => $slice->setUp($context)));
        }

        foreach (ShowcasePhase::cases() as $phase) {
            if ($created === []) {
                break;
            }

            if ($phase === ShowcasePhase::Close) {
                $this->close($context, $created);

                continue;
            }

            $context->note(sprintf('Phase %s: %d event(s).', $phase->value, count($created)));

            foreach ($created as $event) {
                foreach ($slices as $index => $slice) {
                    $seconds[$index] += $this->timed(fn () => $context->inBrand(fn () => $context->clock()->at(
                        $event->momentFor($phase),
                        fn () => $slice->seed($phase, $event, $context),
                    )));
                }
            }
        }

        foreach ($slices as $index => $slice) {
            $seconds[$index] += $this->timed(fn () => $context->inBrand(fn () => $slice->finish($context)));
        }

        $context->note('Seconds per slice: '.implode(', ', array_map(
            fn (string $class, float $spent): string => sprintf('%s %.1f', str_replace(['Showcase', 'Slice'], '', class_basename($class)), $spent),
            self::SLICES,
            $seconds,
        )).'.');
    }

    /**
     * How long `$callback` took, in seconds of wall time (the slices'
     * share of a run, printed at its end).
     */
    private function timed(Closure $callback): float
    {
        $started = hrtime(true);

        $callback();

        return (hrtime(true) - $started) / 1e9;
    }

    /**
     * The `Close` phase: the closing transitions, and nothing else.
     *
     * @param  list<ShowcaseEvent>  $created
     */
    private function close(ShowcaseContext $context, array $created): void
    {
        foreach ($created as $event) {
            $context->inBrand(fn () => $this->events->close($event, $context->clock()));
        }

        $closed = array_filter($created, fn (ShowcaseEvent $event): bool => $event->stage->openState() !== $event->stage->lifecycleState());

        if ($closed !== []) {
            $context->note('Closed: '.implode(', ', array_map(
                fn (ShowcaseEvent $event): string => "{$event->event->slug} ({$event->event->state->value})",
                array_values($closed),
            )).'.');
        }
    }

    /**
     * The brand's address on the scheme the instance itself is served on.
     */
    private function url(string $host): string
    {
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME);

        return (is_string($scheme) && $scheme !== '' ? $scheme : 'http').'://'.$host;
    }
}
