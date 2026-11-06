<?php

declare(strict_types=1);

namespace Konventix\Platform\DryRun;

use Closure;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Storage\DiskResolver;

/**
 * Whether this request is a dry run, and the central stops that make one
 * honest (#735, spec §4.5).
 *
 * `DryRun` (Extensibility) rolls the database back, which leaves everything
 * that is not the database: mail, notifications, queued work, files, calls
 * to a payment provider or any other service. Checking the flag in every
 * Action is easy to forget, so `run()` closes those doors once, for the
 * whole request, and restores them afterwards (Octane keeps the process):
 *
 * - mail, notifications and queued jobs are faked, so nothing is sent or
 *   queued (the DB queue would roll back, Redis would not);
 * - every filesystem disk becomes a `DryRunFilesystem`: reads pass through,
 *   writes pretend (`DiskResolver` builds brand disks through it too);
 * - the `Http` facade refuses every outbound request with `DryRunBlocked`;
 * - payment providers bind a refusing API while `active()` (Commerce's
 *   service provider reads this context).
 *
 * What these cannot cover is anything that talks to the outside without the
 * framework: `Process`, raw sockets, a client built with `new` that is not
 * bound in the container. An Action that does this must read `active()` and
 * call `refuse()`; `DryRunSafeRoutesTest` scans for the known cases.
 *
 * An Action that wants to say what it would have done reads `active()`,
 * skips the external part and still validates and computes. Scoped binding:
 * one instance per request, cleared between Octane requests.
 */
final class DryRunContext
{
    private bool $active = false;

    /** @var array<string, mixed> */
    private array $notes = [];

    public function active(): bool
    {
        return $this->active;
    }

    /**
     * Runs the callback as a dry run with the central stops closed.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Closure $callback): mixed
    {
        if ($this->active) {
            return $callback();
        }

        $restore = $this->closeDoors();
        $this->active = true;
        $this->notes = [];

        try {
            return $callback();
        } finally {
            $this->active = false;

            foreach (array_reverse($restore) as $undo) {
                $undo();
            }
        }
    }

    /**
     * What an Action found out while computing instead of acting (#743), for
     * the endpoint to put in its answer: the money limit's verdict, say.
     * Only kept inside a dry run.
     */
    public function note(string $key, mixed $value): void
    {
        if ($this->active) {
            $this->notes[$key] = $value;
        }
    }

    /** @return array<string, mixed> */
    public function notes(): array
    {
        return $this->notes;
    }

    /** Stops an effect that has no honest simulation. A no-op outside a dry run. */
    public function refuseIfActive(string $effect): void
    {
        if ($this->active) {
            throw new DryRunBlocked($effect);
        }
    }

    /**
     * Runs a real effect, or hands back what a dry run answers instead.
     *
     * @template T
     * @template D
     *
     * @param  Closure(): T  $effect
     * @param  D  $simulated
     * @return T|D
     */
    public function unlessDryRun(Closure $effect, mixed $simulated = null): mixed
    {
        return $this->active ? $simulated : $effect();
    }

    /** @return list<Closure(): void> */
    private function closeDoors(): array
    {
        $restore = [];

        foreach ([Mail::class, Notification::class, Queue::class] as $facade) {
            $original = $facade::getFacadeRoot();
            $facade::fake();
            $restore[] = static fn () => $facade::swap($original);
        }

        $http = Http::getFacadeRoot();
        $refusing = new HttpFactory;
        $refusing->fake(static fn () => throw new DryRunBlocked('an outside service over HTTP'));
        Http::swap($refusing);
        $restore[] = static fn () => Http::swap($http);

        $disks = Storage::getFacadeRoot();
        Storage::swap(new DryRunDisks($disks));
        $restore[] = static function () use ($disks): void {
            Storage::swap($disks);
            app()->forgetInstance(DiskResolver::class);
        };

        return $restore;
    }
}
