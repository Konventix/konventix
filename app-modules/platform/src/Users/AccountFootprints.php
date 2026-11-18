<?php

declare(strict_types=1);

namespace Konventix\Platform\Users;

use InvalidArgumentException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Data\AccountFootprintLine;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * The account page's counted lines (#800), asked of every module's
 * `AccountFootprintSource`. Registered at boot through
 * `ModuleServiceProvider::registerAccountFootprints()`.
 *
 * Copies the registries' guards: a source is asked only for the brands its
 * module is on for, a source that returns null (the viewer may not run its
 * Query) leaves no line, and one that throws loses only its own line. A
 * singleton holding boot-time registrations only.
 */
final class AccountFootprints
{
    /** @var array<string, AccountFootprintSource> */
    private array $sources = [];

    public function add(AccountFootprintSource $source): void
    {
        if (isset($this->sources[$source->key()])) {
            throw new InvalidArgumentException("Account footprint {$source->key()} is already registered.");
        }

        $this->sources[$source->key()] = $source;
    }

    /**
     * @param  list<string>  $brandIds  the brands the viewer's console reaches
     * @return list<AccountFootprintLine>
     */
    public function linesFor(Actor $actor, string $userId, array $brandIds): array
    {
        $gate = app(ModuleGate::class);
        $lines = [];

        foreach ($this->sources as $source) {
            $brands = array_values(array_filter(
                $brandIds,
                static fn (string $brandId): bool => $gate->isActiveForBrand($source->module(), $brandId),
            ));

            if ($brands === []) {
                continue;
            }

            try {
                $count = $source->count($actor, $userId, $brands);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            if ($count !== null) {
                $lines[] = new AccountFootprintLine($source->key(), $source->label(), $count);
            }
        }

        return $lines;
    }
}
