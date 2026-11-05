<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;

/**
 * Who may play at one showcase event: the demo accounts that hold a valid
 * ticket in their own name for it (D-CMP-40), read once from Admission's
 * table (the host may read any module's models, ADR-0004). Tickets and
 * holders are the Ticketing and Admission slices' (STORY.md interfaces:
 * "every confirmed single ticket held by its buyer"); this slice only asks.
 *
 * Only tickets people **bought for themselves** count: an entry locks its
 * players' tickets (D-CMP-39, ADR-0085), and a locked ticket's holder cannot
 * change. Tickets on somebody else's order (Ben's row, claim links, a
 * take-back) and crew badges (released with a shift) are the ones the
 * other slices still move, so they are left free.
 *
 * The bulk members form a pool handed out in member order, so the same seed
 * gives the same teams. Personas are never in the pool: David, Ben and Anna
 * are placed by name where STORY.md puts them, the others never play. The
 * tournament desk's volunteer ({@see self::DESK_MEMBER}) stays out too.
 *
 * `take()` walks the pool and starts over once it is used up, so a second
 * competition of a small event reuses people from the first one (a person
 * may play in several competitions, D-CMP-48 is per competition); within one
 * competition nobody is handed out twice.
 */
final class ShowcasePlayers
{
    /**
     * The member who sits at the tournament desk and confirms times. No
     * persona stands for the desk, and a desk Action names a person
     * (`VerifyScoreEntry`), so member 001 — the oldest account, there for
     * every edition — is the volunteer.
     */
    public const int DESK_MEMBER = 1;

    /** @var list<string> */
    private array $pool;

    private int $cursor = 0;

    /** @var array<string, true> handed out for the current competition */
    private array $taken = [];

    /**
     * @param  array<string, true>  $holders  user ids holding a valid ticket
     * @param  list<string>  $pool  bulk members among them, in member order
     * @param  array<string, string>  $personas  persona value => user id
     */
    private function __construct(
        private readonly array $holders,
        array $pool,
        private readonly array $personas,
        private readonly ?string $desk,
    ) {
        $this->pool = $pool;
    }

    public static function at(Event $event, ShowcaseContext $context): self
    {
        $holders = array_fill_keys(array_map(strval(...), Admission::withoutBrandScope()
            ->where('brand_id', $context->brand()->getKey())
            ->where('event_id', $event->getKey())
            ->whereNotNull('holder_user_id')
            ->whereColumn('holder_user_id', 'buyer_user_id')
            ->whereNotNull('registration_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->distinct()
            ->pluck('holder_user_id')
            ->all()), true);

        $desk = $context->members()->get(self::DESK_MEMBER - 1);
        $deskId = $desk instanceof User ? (string) $desk->getKey() : null;

        $pool = array_values($context->members()
            ->map(fn (User $member): string => (string) $member->getKey())
            ->filter(fn (string $id): bool => isset($holders[$id]) && $id !== $deskId)
            ->all());

        $personas = [];

        foreach (Persona::cases() as $persona) {
            $personas[$persona->value] = (string) $context->persona($persona)->getKey();
        }

        return new self($holders, $pool, $personas, $deskId);
    }

    /** How many members could play at all. */
    public function poolSize(): int
    {
        return count($this->pool);
    }

    /** The persona's id when they hold a ticket for this event, else null. */
    public function persona(Persona $persona): ?string
    {
        $id = $this->personas[$persona->value] ?? null;

        return $id !== null && isset($this->holders[$id]) ? $id : null;
    }

    /** Whether the person holds a valid ticket for this event. */
    public function holds(string $userId): bool
    {
        return isset($this->holders[$userId]);
    }

    /** The desk volunteer's id (member 001), whether or not they hold a ticket. */
    public function desk(): ?string
    {
        return $this->desk;
    }

    /**
     * Starts handing out for the next competition: nobody is taken twice
     * within one.
     */
    public function nextCompetition(): void
    {
        $this->taken = [];
    }

    /**
     * Marks people the caller placed by hand (a persona, a co-holder of a
     * row) as taken for the current competition.
     *
     * @param  list<string>  $userIds
     */
    public function reserve(array $userIds): void
    {
        foreach ($userIds as $userId) {
            $this->taken[$userId] = true;
        }
    }

    /**
     * Up to `$count` members not yet taken in the current competition;
     * fewer when the pool runs out.
     *
     * @return list<string>
     */
    public function take(int $count): array
    {
        $picked = [];
        $size = count($this->pool);

        for ($looked = 0; $looked < $size && count($picked) < $count; $looked++) {
            $candidate = $this->pool[$this->cursor % $size];
            $this->cursor++;

            if (isset($this->taken[$candidate])) {
                continue;
            }

            $this->taken[$candidate] = true;
            $picked[] = $candidate;
        }

        return $picked;
    }

    /**
     * How many members are still free for the current competition.
     */
    public function free(): int
    {
        return count(array_filter($this->pool, fn (string $id): bool => ! isset($this->taken[$id])));
    }
}
