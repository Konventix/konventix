<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use LogicException;

/**
 * What every slice is handed: the foundation the orchestrator built before
 * the first phase, and the tools to write through.
 *
 * - `brand()`, `operator()`: the demo brand and the operator it belongs to.
 * - `venues()`: "Demo-Halle" (main, every event but the Turniertag) and
 *   "Demo-Turnhalle" (the Turniertag's), `mainVenue()`/`secondVenue()`.
 * - `persona(Persona::Anna)`: the seven log-in accounts; `members()`: the
 *   150 bulk members (`demo-member-001` … `-150`), in that order.
 * - `media()`: the brand's media library from `DemoMediaSeeder`, keyed
 *   `logo`, `hero`, `badge-background`, `sponsor-northwind`,
 *   `sponsor-hexatech`.
 * - `dispatcher()`: the ActionDispatcher as `Actor::system('showcase-seed')`;
 *   `as('<module>')` as `<module>:showcase-seed`, which is what a slice
 *   dispatches a module's Actions as.
 * - `clock()`: the travelled clock ({@see ShowcaseClock}); the orchestrator
 *   already runs each `seed()` under the event's phase moment.
 * - `note('…')`: one line of console output.
 * - `inBrand(fn)`: re-pins the brand and its permission team id
 *   (ADR-0010, ADR-0013). The orchestrator wraps every slice call in it,
 *   and the command re-pins after every synchronous job; call it again only
 *   around code that forgot the brand on purpose.
 * - `event(ShowcaseStage::Presale)`: an event by its stage, read from the
 *   database (the live edition: the running one, else the latest).
 */
final class ShowcaseContext
{
    /**
     * @param  Collection<int, Venue>  $venues  main venue first
     * @param  array<string, User>  $personas  keyed by `Persona::value`
     * @param  Collection<int, User>  $members
     * @param  array<string, MediaItem>  $media
     * @param  Closure(Brand, Closure): mixed  $pin
     * @param  Closure(string): void  $output
     */
    public function __construct(
        private readonly Brand $brand,
        private readonly Operator $operator,
        private readonly Collection $venues,
        private readonly array $personas,
        private readonly Collection $members,
        private readonly array $media,
        private readonly ActionDispatcher $dispatcher,
        private readonly ShowcaseClock $clock,
        private readonly Closure $pin,
        private readonly Closure $output,
    ) {}

    public function brand(): Brand
    {
        return $this->brand;
    }

    public function operator(): Operator
    {
        return $this->operator;
    }

    /**
     * @return Collection<int, Venue>
     */
    public function venues(): Collection
    {
        return $this->venues;
    }

    public function mainVenue(): Venue
    {
        return $this->venueNamed(ShowcaseBrandSeeder::MAIN_VENUE);
    }

    public function secondVenue(): Venue
    {
        return $this->venueNamed(ShowcaseBrandSeeder::SECOND_VENUE);
    }

    public function persona(Persona $persona): User
    {
        return $this->personas[$persona->value]
            ?? throw new LogicException("The showcase persona [{$persona->value}] was not seeded.");
    }

    /**
     * @return Collection<int, User>
     */
    public function members(): Collection
    {
        return $this->members;
    }

    /**
     * @return array<string, MediaItem>
     */
    public function media(): array
    {
        return $this->media;
    }

    public function dispatcher(): ActionDispatcher
    {
        return $this->dispatcher->as(Actor::system('showcase-seed'));
    }

    /**
     * The dispatcher as the module-named system actor `<module>:showcase-seed`.
     */
    public function as(string $module): ActionDispatcher
    {
        return $this->dispatcher->as(Actor::system("{$module}:showcase-seed"));
    }

    public function clock(): ShowcaseClock
    {
        return $this->clock;
    }

    public function note(string $line): void
    {
        ($this->output)($line);
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function inBrand(Closure $callback): mixed
    {
        return ($this->pin)($this->brand, $callback);
    }

    /**
     * The demo brand's event for a stage. The live edition is the running
     * one covering the real now, else the latest one.
     */
    public function event(ShowcaseStage $stage): ?Event
    {
        return $this->inBrand(function () use ($stage): ?Event {
            if ($stage !== ShowcaseStage::Live) {
                return Event::query()->firstWhere('slug', $stage->slug($this->clock->realNow()));
            }

            $editions = Event::query()
                ->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')
                ->orderByDesc('starts_at')
                ->get();
            $now = $this->clock->realNow();

            return $editions->first(fn (Event $edition): bool => $edition->state === EventLifecycleState::Running
                && CarbonImmutable::instance($edition->startsAtInstant())->lessThanOrEqualTo($now)
                && CarbonImmutable::instance($edition->endsAtInstant())->greaterThan($now))
                ?? $editions->first();
        });
    }

    private function venueNamed(string $name): Venue
    {
        return $this->venues->first(fn (Venue $venue): bool => $venue->name === $name)
            ?? throw new LogicException("The showcase venue [{$name}] was not seeded.");
    }
}
