<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Floor;

use Closure;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Actions\MoveRowClaim;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;

/**
 * Who sits where (STORY.md: "about 60% of seat holders have picked"), on the
 * claims and tickets Ticketing and Admission leave behind — this slice never
 * creates a claim or a ticket itself; without them it says so and moves on.
 *
 * - `Entries`: Ben's "10er Reihe" claim on Vorverkauf and Live is moved by
 *   the organisers to its row in the Clan-Bereich (Reihe B1 / C1) when the
 *   checkout gave it another one, and named "Bens Clan" — by Ben himself
 *   before the event, by the organisers once it runs.
 * - `Seating`: the organisers reserve the Orga-Tisch (Vorverkauf, Live);
 *   Ben and three of his holders pick their seats in the row (the others stay
 *   unpicked); about 60% of the single tickets pick a seat (Anna and David
 *   always), the organisers place every assign-mode claim and two people on
 *   accessible places, and everyone else stays on the "without seat" list.
 *   For past events the picks are spread over the window.
 *
 * Every write is a Resources Action as `resources:showcase-seed`: the
 * holder's or registrant's pick in `registrant` mode attributed to them, the
 * organisers' placements in `operator` mode attributed to the crew lead.
 */
final class ShowcaseSeating
{
    public const string BEN_GROUP_NAME = 'Bens Clan';

    /** Of every five single tickets, this many pick (60%). */
    private const int PICKS_PER_FIVE = 3;

    /** Ben picks, and this many of his other holders. */
    private const int ROW_HOLDERS_PICKING = 3;

    /** People the organisers seat on accessible places. */
    private const int ACCESSIBLE_PLACEMENTS = 2;

    public function __construct(private readonly ShowcaseFloorPlans $plans) {}

    /** The row Ben's clan sits in on a stage, or null where he has none. */
    public static function benRow(ShowcaseStage $stage): ?string
    {
        return match ($stage) {
            ShowcaseStage::Presale => Saalplan::rowLabel('B', 1),
            ShowcaseStage::Live => Saalplan::rowLabel('C', 1),
            default => null,
        };
    }

    /**
     * Ben's row: moved to the Clan-Bereich where the checkout put it
     * elsewhere, and named.
     */
    public function rowGroups(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $label = self::benRow($event->stage);
        $plan = $this->plans->existingPlan($event);

        if ($label === null || $plan === null) {
            return;
        }

        $ben = $context->persona(Persona::Ben);
        $claim = ResourceClaim::query()
            ->where('event_id', $event->event->getKey())
            ->where('registrant_user_id', $ben->getKey())
            ->whereNotNull('row_seats_min')
            ->where('state', '!=', ClaimState::Released->value)
            ->oldest()
            ->first();

        if ($claim === null) {
            $context->note("  Floor {$event->event->slug}: \"".self::BEN_GROUP_NAME."\" skipped, Ben's 10er Reihe (Ticketing) missing.");

            return;
        }

        $row = SeatRow::query()->where('plan_id', $plan->getKey())->where('label', $label)->first();
        $resources = $context->as('resources');

        if ($row !== null && ($claim->seat_row_id !== $row->getKey() || $claim->state !== ClaimState::Placed)) {
            try {
                $resources->dispatch(MoveRowClaim::class, $claim, $row, MoveRowClaim::ACTOR_OPERATOR, (string) ShowcaseCrew::lead($context)->getKey());
            } catch (ValidationException $exception) {
                $context->note("  Floor {$event->event->slug}: Ben's row not moved to {$label} (".collect($exception->errors())->flatten()->first().').');
            }

            $claim->refresh();
        }

        if ($claim->group_name === self::BEN_GROUP_NAME) {
            return;
        }

        // Before the doors open the buyer names the group himself; once the
        // event runs only the organisers may (SetRowGroupName).
        $byBen = $event->stage === ShowcaseStage::Presale;

        $resources->dispatch(
            SetRowGroupName::class,
            $claim,
            self::BEN_GROUP_NAME,
            $byBen ? SetRowGroupName::ACTOR_REGISTRANT : SetRowGroupName::ACTOR_OPERATOR,
            $byBen ? (string) $ben->getKey() : (string) ShowcaseCrew::lead($context)->getKey(),
        );
    }

    /**
     * The `Seating` phase of an event with a published plan.
     */
    public function picks(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $plan = $this->plans->existingPlan($event);

        if ($plan === null || $plan->published_at === null) {
            return;
        }

        if (in_array($event->stage, [ShowcaseStage::Presale, ShowcaseStage::Live], true)) {
            $this->plans->reserveOrgaTable($event, $context);
        }

        $claims = ResourceClaim::query()
            ->where('event_id', $event->event->getKey())
            ->where('state', '!=', ClaimState::Released->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($claims->isEmpty()) {
            // Nothing is on sale on Ankündigung yet, and the Turniertag's
            // tickets carry no seat; anywhere else the claims are Ticketing's.
            if (! in_array($event->stage, [ShowcaseStage::Announced, ShowcaseStage::Cancelled], true)) {
                $context->note("  Floor {$event->event->slug}: seat picks skipped, no seat claims (Ticketing) yet.");
            }

            return;
        }

        $tickets = ResourceAdmission::query()
            ->whereIn('registration_id', $claims->pluck('registration_id')->all())
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->orderBy('id')
            ->get()
            ->groupBy('registration_id');

        $steps = [
            ...$this->rowSteps($claims->filter(fn (ResourceClaim $claim): bool => $claim->isRowClaim()), $tickets, $context),
            ...$this->singleSteps($claims->reject(fn (ResourceClaim $claim): bool => $claim->isRowClaim()), $tickets, $event, $context),
        ];
        $count = count($steps);
        $seated = 0;

        foreach ($steps as $index => $step) {
            $seated += (int) $context->clock()->at($event->spread(ShowcasePhase::Seating, $index, $count), $step);
        }

        $context->note("  Floor {$event->event->slug}: {$seated} seat(s) picked or placed for {$claims->count()} claim(s).");
    }

    /**
     * Ben and three of his holders pick in his row; on another row ticket
     * three of every five holders.
     *
     * @param  Collection<int, ResourceClaim>  $claims
     * @param  Collection<array-key, EloquentCollection<int, ResourceAdmission>>  $tickets
     * @return list<Closure(): bool>
     */
    private function rowSteps(Collection $claims, Collection $tickets, ShowcaseContext $context): array
    {
        $ben = (string) $context->persona(Persona::Ben)->getKey();
        $steps = [];

        foreach ($claims as $claim) {
            if ($claim->state !== ClaimState::Placed || $claim->seat_row_id === null) {
                continue;
            }

            $held = ($tickets->get($claim->registration_id) ?? new EloquentCollection)
                ->filter(fn (ResourceAdmission $ticket): bool => $ticket->holder_user_id !== null)
                ->sortBy(fn (ResourceAdmission $ticket): string => ($ticket->holder_user_id === $ben ? '0' : '1').$ticket->id)
                ->values();
            $isBens = $claim->registrant_user_id === $ben;

            foreach ($held as $index => $ticket) {
                $picks = $isBens ? $index <= self::ROW_HOLDERS_PICKING : $index % 5 < self::PICKS_PER_FIVE;

                if ($picks) {
                    $steps[] = fn (): bool => $this->pickInRow($claim, $ticket, $context);
                }
            }
        }

        return $steps;
    }

    /**
     * @param  Collection<int, ResourceClaim>  $claims
     * @param  Collection<array-key, EloquentCollection<int, ResourceAdmission>>  $tickets
     * @return list<Closure(): bool>
     */
    private function singleSteps(Collection $claims, Collection $tickets, ShowcaseEvent $event, ShowcaseContext $context): array
    {
        $personas = [(string) $context->persona(Persona::Anna)->getKey(), (string) $context->persona(Persona::David)->getKey()];
        $pool = new ShowcaseSeatPool($event);
        $steps = [];
        $unit = 0;
        $accessible = 0;

        // Personas first, so the rule below never leaves them out.
        $ordered = $claims->sortBy(fn (ResourceClaim $claim): string => (in_array($claim->registrant_user_id, $personas, true) ? '0' : '1').$claim->created_at?->format('YmdHisu').$claim->id);

        foreach ($ordered as $claim) {
            $own = $tickets->get($claim->registration_id) ?? new EloquentCollection;
            $isPersona = in_array($claim->registrant_user_id, $personas, true);

            if ($claim->seating_mode === SeatingMode::Assign) {
                $steps[] = fn (): bool => $this->placeByOrganisers($claim, $own, $pool, $context, accessible: false);

                continue;
            }

            if (! $isPersona && $accessible < self::ACCESSIBLE_PLACEMENTS && $claim->quantity === 1) {
                $accessible++;
                $steps[] = fn (): bool => $this->placeByOrganisers($claim, $own, $pool, $context, accessible: true);

                continue;
            }

            if ($own->isEmpty()) {
                if ($isPersona || $unit++ % 5 < self::PICKS_PER_FIVE) {
                    $steps[] = fn (): bool => $this->pickForRegistration($claim, $pool, $context);
                }

                continue;
            }

            foreach ($own as $ticket) {
                if ($isPersona || $unit++ % 5 < self::PICKS_PER_FIVE) {
                    $steps[] = fn (): bool => $this->pickForTicket($claim, $ticket, $pool, $context);
                }
            }
        }

        return $steps;
    }

    private function pickInRow(ResourceClaim $claim, ResourceAdmission $ticket, ShowcaseContext $context): bool
    {
        if ($this->ticketSeated($claim, $ticket)) {
            return false;
        }

        $place = ResourceBooking::query()
            ->join('resources', 'resources.id', '=', 'resource_bookings.resource_id')
            ->where('resource_bookings.claim_id', $claim->getKey())
            ->whereNull('resource_bookings.admission_id')
            ->whereIn('resource_bookings.state', BookingState::occupyingValues())
            ->orderBy('resources.seat_row_position')
            ->value('resources.id');

        if ($place === null) {
            return false;
        }

        return $this->attempt($context, fn () => $context->as('resources')->dispatch(
            AssignPlaceToAdmission::class,
            $claim,
            $ticket,
            (string) $place,
            AssignPlaceToAdmission::ACTOR_REGISTRANT,
            (string) $ticket->holder_user_id,
        ));
    }

    private function pickForTicket(ResourceClaim $claim, ResourceAdmission $ticket, ShowcaseSeatPool $pool, ShowcaseContext $context): bool
    {
        if ($this->ticketSeated($claim, $ticket)) {
            return false;
        }

        foreach ($pool->take($claim, 3) as $place) {
            $picked = $this->attempt($context, fn () => $context->as('resources')->dispatch(
                AssignPlaceToAdmission::class,
                $claim,
                $ticket,
                $place,
                AssignPlaceToAdmission::ACTOR_REGISTRANT,
                $ticket->holder_user_id ?? $claim->registrant_user_id,
            ));

            if ($picked) {
                return true;
            }
        }

        return false;
    }

    /**
     * A claim whose registration has no tickets in Resources' copy picks at
     * registration level, every place of its quantity at once.
     */
    private function pickForRegistration(ResourceClaim $claim, ShowcaseSeatPool $pool, ShowcaseContext $context): bool
    {
        if ($claim->refresh()->state === ClaimState::Placed) {
            return false;
        }

        $places = $pool->take($claim, $claim->quantity);

        return $places !== [] && $this->attempt($context, fn () => $context->as('resources')->dispatch(
            AssignPlacesToRegistration::class,
            $claim,
            $places,
            AssignPlacesToRegistration::ACTOR_REGISTRANT,
            $claim->registrant_user_id,
        ));
    }

    /**
     * The organisers' "Assign seat" (`PlaceClaimForOperator`): an assign-mode
     * claim, or a person seated on an accessible place.
     *
     * @param  Collection<int, ResourceAdmission>  $tickets
     */
    private function placeByOrganisers(ResourceClaim $claim, Collection $tickets, ShowcaseSeatPool $pool, ShowcaseContext $context, bool $accessible): bool
    {
        if ($claim->refresh()->state === ClaimState::Placed) {
            return false;
        }

        $wanted = $tickets->isEmpty() ? $claim->quantity : min($claim->quantity, $tickets->count());
        $places = $accessible ? $pool->takeAccessible($claim, $wanted) : $pool->take($claim, $wanted);

        if (count($places) < $wanted) {
            return false;
        }

        $assignments = [];

        foreach ($places as $index => $place) {
            $assignments[] = ['admissionId' => $tickets->get($index)?->getKey(), 'placeId' => $place];
        }

        return $this->attempt($context, fn () => $context->as('resources')->dispatch(
            PlaceClaimForOperator::class,
            $claim,
            new OperatorPlacementData(assignments: $assignments),
            (string) ShowcaseCrew::lead($context)->getKey(),
        ));
    }

    private function ticketSeated(ResourceClaim $claim, ResourceAdmission $ticket): bool
    {
        return ResourceBooking::query()
            ->where('claim_id', $claim->getKey())
            ->where('admission_id', $ticket->getKey())
            ->whereIn('state', BookingState::occupyingValues())
            ->exists();
    }

    /**
     * A pick the Action refuses (a place taken meanwhile, a ticket not
     * seatable) is reported, not fatal.
     *
     * @param  Closure(): mixed  $pick
     */
    private function attempt(ShowcaseContext $context, Closure $pick): bool
    {
        try {
            $pick();

            return true;
        } catch (ValidationException|ResourceUnavailableException $exception) {
            $message = $exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : $exception->getMessage();
            $context->note("  Floor: a seat pick was refused ({$message}).");

            return false;
        }
    }
}
