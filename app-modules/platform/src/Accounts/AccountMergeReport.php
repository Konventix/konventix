<?php

declare(strict_types=1);

namespace Konventix\Platform\Accounts;

use Closure;

/**
 * What an account merge moved and where two rows of the same person
 * collided (#285, spec B8). Identity's `MergeUserAccounts` binds a fresh
 * instance for the duration of one merge and dispatches `AccountsMerged`;
 * every module's `Move<Module>DataOnAccountsMerged` listener resolves it at
 * call time and writes into it — counts per module and label, and one
 * conflict line per colliding row. The console shows `toArray()` after a
 * merge and for a preview; the audit entry carries the counts.
 *
 * Labels are English sentences the console translates. Ids of other people
 * never go in here: a label names a kind of row, never a row.
 *
 * In dry-run mode (`isDryRun()`) the same listeners run inside a
 * transaction Identity rolls back; a listener skips only what a rollback
 * cannot undo (a cache forget).
 *
 * Bound `scoped()`: a merge in one Octane request never sees another's lines.
 */
final class AccountMergeReport
{
    /** @var array<string, array{module: string, what: string, count: int}> */
    private array $moved = [];

    /** @var list<array{module: string, what: string, resolution: string, detail?: string}> */
    private array $conflicts = [];

    /** @var array<string, array<string, true>> kind => ids that stay on the closed account */
    private array $kept = [];

    /** @var list<Closure(): void> */
    private array $afterListeners = [];

    private bool $listening = false;

    public function __construct(private readonly bool $dryRun = false) {}

    /**
     * A row one module leaves on the closed account on purpose (a completed
     * shift that collides with the survivor's), named by `$kind` and id so a
     * module whose rows hang off it (the crew badge behind an assignment)
     * can leave those behind too (#432). Ids of rows, never of people.
     */
    public function keepOnClosedAccount(string $kind, string $id): void
    {
        $this->kept[$kind][$id] = true;
    }

    /**
     * @return list<string>
     */
    public function keptOnClosedAccount(string $kind): array
    {
        return array_map(strval(...), array_keys($this->kept[$kind] ?? []));
    }

    /**
     * Work that needs every other module's listener to have decided first
     * (it reads `keptOnClosedAccount()`). Runs inside the merge transaction
     * once all listeners are through; where no merge is collecting (a listener
     * driven on its own) it runs at once.
     *
     * @param  Closure(): void  $work
     */
    public function afterListeners(Closure $work): void
    {
        if (! $this->listening) {
            $work();

            return;
        }

        $this->afterListeners[] = $work;
    }

    public function beginListeners(): void
    {
        $this->listening = true;
    }

    public function finishListeners(): void
    {
        $this->listening = false;
        $queued = $this->afterListeners;
        $this->afterListeners = [];

        foreach ($queued as $work) {
            $work();
        }
    }

    public function record(string $module, string $what, int $count): void
    {
        if ($count < 1) {
            return;
        }

        $key = $module."\0".$what;

        $this->moved[$key] = [
            'module' => $module,
            'what' => $what,
            'count' => ($this->moved[$key]['count'] ?? 0) + $count,
        ];
    }

    /**
     * `$detail` names which row collided where the label alone cannot (an API
     * token's name): data, not a sentence, so the console shows it untranslated
     * beside the translated label. Never an id of another person.
     */
    public function conflict(string $module, string $what, string $resolution, ?string $detail = null): void
    {
        $line = ['module' => $module, 'what' => $what, 'resolution' => $resolution];

        if ($detail !== null) {
            $line['detail'] = $detail;
        }

        $this->conflicts[] = $line;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    /**
     * @return array{moved: list<array{module: string, what: string, count: int}>, conflicts: list<array{module: string, what: string, resolution: string, detail?: string}>}
     */
    public function toArray(): array
    {
        return [
            'moved' => array_values($this->moved),
            'conflicts' => $this->conflicts,
        ];
    }
}
