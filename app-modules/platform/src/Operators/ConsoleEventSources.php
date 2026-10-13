<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Closure;

/**
 * Where the console's event selector gets its options. Platform owns the
 * selector and may not read Event's tables (ADR-0004), so the module that
 * owns events registers a source from its own provider
 * (`ModuleServiceProvider::registerConsoleEventSources()`), the way slots
 * and block types are contributed. No source registered means no
 * selector — a build without the Event module simply has none.
 *
 * A second, independent registry does the same for the console's "live"
 * header pill (#342): which events are in `running` state right now. Kept
 * apart from the selector's own registry because the two answer different
 * questions — the selector offers every event to pick from, the pill offers
 * only what is running this second — and a module may want to contribute to
 * one without the other.
 *
 * Singleton: holds closures registered at boot and nothing else.
 */
final class ConsoleEventSources
{
    /** @var list<Closure(?string): list<array{id: string, name: string, brandId: string}>> */
    private array $sources = [];

    /** @var list<Closure(?string): list<array{id: string, name: string, brandId: string, slug: string}>> */
    private array $runningSources = [];

    /**
     * @param  Closure(?string $brandId): list<array{id: string, name: string, brandId: string}>  $source
     */
    public function add(Closure $source): void
    {
        $this->sources[] = $source;
    }

    /**
     * @param  Closure(?string $brandId): list<array{id: string, name: string, brandId: string, slug: string}>  $source
     */
    public function addRunning(Closure $source): void
    {
        $this->runningSources[] = $source;
    }

    public function hasAny(): bool
    {
        return $this->sources !== [];
    }

    /**
     * @return list<array{id: string, name: string, brandId: string}>
     */
    public function eventsFor(?string $brandId): array
    {
        return $this->cached('events', $brandId, $this->sources);
    }

    /**
     * The events in `running` state right now, narrowed to `$brandId` when
     * given. A contributing source is responsible for keeping this within
     * the operator context it runs under (there is no ambient brand on the
     * admin host to scope it for them, ADR-0029).
     *
     * @return list<array{id: string, name: string, brandId: string, slug: string}>
     */
    public function runningFor(?string $brandId): array
    {
        return $this->cached('running', $brandId, $this->runningSources);
    }

    /**
     * Lists are cached per operator (display data only); which of them the
     * user may see is decided live, after the cache, from the console scope.
     * Without an operator or a resolved scope (CLI, brand host) nothing is
     * cached.
     *
     * @template T of array{brandId: string}
     *
     * @param  list<Closure(?string): list<T>>  $sources
     * @return list<T>
     */
    private function cached(string $kind, ?string $brandId, array $sources): array
    {
        $compute = static function () use ($sources, $brandId): array {
            $events = [];

            foreach ($sources as $source) {
                $events = [...$events, ...$source($brandId)];
            }

            return $events;
        };

        $operatorId = app(OperatorContext::class)->id();
        $scope = app(ConsoleScope::class);

        if ($operatorId === null || $scope->operatorId() !== $operatorId) {
            return $compute();
        }

        $events = app(ConsoleShellCache::class)->remember($operatorId, $kind.':'.($brandId ?? 'all'), $compute);
        $reach = $scope->operatorBrandIds();

        return array_values(array_filter($events, static fn (array $event): bool => in_array($event['brandId'], $reach, true)));
    }
}
