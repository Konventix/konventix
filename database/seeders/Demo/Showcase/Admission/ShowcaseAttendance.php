<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Admission;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CancelCheckIn;
use Konventix\Admission\Actions\CheckInFromConsole;
use Konventix\Admission\Actions\CheckInFromDevice;
use Konventix\Admission\Actions\RecordScan;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Exceptions\ConsoleCheckInRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Admission\Support\OwedChecks;
use Konventix\Admission\Support\RecordBadgeIssuance;
use Konventix\Admission\Tokens\IssueAdmissionToken;

/**
 * Who came through the door (SC-A2), through the door's own Actions.
 *
 * **The live edition** is scanned on the real clock, because a KVX1 code only
 * verifies against a signing key that is active *now* (ADR-0033): genuinely
 * signed tokens through `RecordScan`, with `scannedAt` over yesterday and
 * today. Most guests came yesterday, some today; some went home overnight and
 * one in ten of those is back; one in eight never came, and the tickets still
 * waiting for a name stay outside too. Around that: a mangled code (invalid
 * signature), Anna's Vorverkauf ticket shown at the wrong event, a scan undone
 * from the tablet within the five minutes (`CancelCheckIn`), two guests whose
 * code would not load checked in at the console by Hanna
 * (`CheckInFromConsole`) and one checked out there; the crew through the crew
 * door before the doors open, and their badges printed (`RecordBadgeIssuance`), one of
 * them twice. Each scan answers the door checks the ticket owes
 * (`OwedChecks`), as the tablet asks them.
 *
 * **The Rückblick and the Archiv** happened months and years ago, before the
 * brand's signing key existed, so no token of theirs could verify. Their
 * doors are written the way the tablet's name search writes them
 * (`CheckInFromDevice`, the paired tablet, its checkpoint and a scan id) and a
 * few at the console desk, each under the travelled clock at the moment it
 * happened. The Rückblick let everybody in once per day, so one guest who
 * went out late is refused at the door the same night.
 *
 * Tablets were paired by `ShowcaseEntrance`; the time a tablet was last seen
 * is what the entrance API's middleware stamps on every request, written here
 * once from the last scan (no Action writes it).
 *
 * @phpstan-type Doors array<string, array{checkpoint: Checkpoint, tablets: array<string, EntranceDevice>}>
 * @phpstan-type Step array{at: CarbonImmutable, seq: int, kind: 'scan'|'tampered'|'foreign'|'undo'|'device'|'console', admission: Admission, direction: 'in'|'out', door: string|null, tablet: string|null}
 */
final class ShowcaseAttendance
{
    /** Crew badges printed at the live edition; the first one is reprinted. */
    public const int CREW_BADGES = 3;

    /** What the tablets' name tag says when no crew member is named (D-ENT-02). */
    public const string DOOR_TEAM = 'Einlass-Team';

    private string $eventId = '';

    /** The order of steps at the same moment: as planned. */
    private int $seq = 0;

    private string $zone = 'UTC';

    /** @var array<string, string> local date => event-day id */
    private array $days = [];

    /** @var array<string, string> admission id => its current KVX1 token */
    private array $tokens = [];

    /** @var array<string, CarbonImmutable> device id => last scan */
    private array $lastSeen = [];

    private OperatorAttribution $attribution;

    public function __construct(private readonly IssueAdmissionToken $issueToken)
    {
        $this->attribution = new OperatorAttribution;
    }

    public function record(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        if (! in_array($showcase->stage, [ShowcaseStage::Live, ShowcaseStage::Concluded, ShowcaseStage::Archived], true)) {
            return;
        }

        $this->eventId = $showcase->event->getKey();
        $this->seq = 0;
        $this->tokens = [];
        $this->lastSeen = [];
        $this->attribution = new OperatorAttribution;

        $admissions = Admission::query()->where('event_id', $this->eventId)->pluck('id');

        if (CheckIn::query()->whereIn('admission_id', $admissions)->exists()) {
            return;
        }

        $doors = $this->doors();

        if (($doors[ShowcaseEntrance::MAIN_DOOR]['tablets'] ?? []) === []) {
            $context->note("admission: {$showcase->event->slug} check-ins skipped, its main door has no tablet.");

            return;
        }

        $this->calendar();
        [$guests, $crew] = $this->attendees($context);

        if ($guests->isEmpty() && $crew->isEmpty()) {
            $context->note("admission: {$showcase->event->slug} check-ins skipped, no named ticket (Ticketing's orders or Floor's crew missing).");

            return;
        }

        $steps = $showcase->stage === ShowcaseStage::Live
            ? $this->livePlan($showcase, $context, $doors, $guests, $crew)
            : $this->pastPlan($showcase, $doors, $guests, $crew);

        usort($steps, fn (array $a, array $b): int => [$a['at']->getTimestamp(), $a['seq']] <=> [$b['at']->getTimestamp(), $b['seq']]);

        $live = $showcase->stage === ShowcaseStage::Live;

        foreach ($steps as $step) {
            $live
                ? $context->clock()->real(fn () => $this->run($step, $context, $doors))
                : $context->clock()->at($step['at'], fn () => $this->run($step, $context, $doors));
        }

        $this->stampLastSeen($doors);

        if ($live) {
            $context->clock()->real(fn () => $this->printCrewBadges($crew, $context));
        }
    }

    /**
     * The live edition: yesterday from ten, today from nine (or from just after
     * midnight when the run is that early), never later than a few minutes ago.
     *
     * @param  Doors  $doors
     * @param  Collection<int, Admission>  $guests  personas first
     * @param  Collection<int, Admission>  $crew
     * @return list<Step>
     */
    private function livePlan(ShowcaseEvent $showcase, ShowcaseContext $context, array $doors, Collection $guests, Collection $crew): array
    {
        $now = $context->clock()->realNow()->setTimezone($this->zone);
        $day1 = CarbonImmutable::instance($showcase->startsAt())->setTimezone($this->zone)->startOfDay();
        $today = $now->startOfDay();
        [$day2From, $day2To] = [$today->setTime(9, 0), $now->subMinutes(5)];

        if ($day2To->lessThan($day2From->addMinutes(30))) {
            [$day2From, $day2To] = [$today->addMinutes(5), $now->subMinute()];
        }

        $hasDay2 = $today->greaterThan($day1) && $day2To->greaterThan($day2From);
        $main = ShowcaseEntrance::MAIN_DOOR;
        $tablet = $this->tabletPicker($doors, $main);
        $returnDoor = $this->doorWithTablets($doors, ShowcaseEntrance::INFOPOINT_DOOR) ?? $main;
        $crewDoor = $this->doorWithTablets($doors, ShowcaseEntrance::CREW_DOOR) ?? $main;
        $personas = $this->personaIds($context);
        $anna = $context->persona(Persona::Anna)->getKey();

        $day1Arrivals = [];
        $day2Arrivals = [];
        $overnight = [];
        $back = [];

        foreach ($guests->values() as $i => $guest) {
            if (in_array($guest->holder_user_id, $personas, true)) {
                $day1Arrivals[] = $guest;

                continue;
            }

            match (true) {
                $i % 8 === 7 => null,
                $i % 8 === 6 && $hasDay2 => $day2Arrivals[] = $guest,
                default => $day1Arrivals[] = $guest,
            };

            if ($i % 8 < 6 && $i % 5 === 0) {
                $overnight[] = $guest;

                if ($i % 10 === 0 && $hasDay2) {
                    $back[] = $guest;
                }
            }
        }

        $steps = [];
        $consoleIn = 0;
        $consoleOut = false;
        $tampered = 0;
        $undone = false;

        foreach ($day1Arrivals as $k => $guest) {
            $at = $this->between($day1->setTime(10, 0), $day1->setTime(20, 0), $k, count($day1Arrivals));
            $isPersona = in_array($guest->holder_user_id, $personas, true);
            $isOvernight = in_array($guest, $overnight, true);

            // The code would not load: checked in by name at the console desk.
            if (! $isPersona && ! $isOvernight && $consoleIn < 2 && $k % 8 === 3) {
                $consoleIn++;
                $steps[] = $this->step($at, 'console', $guest);

                continue;
            }

            if (! $isPersona && $tampered < 3 && $k % 9 === 4) {
                $tampered++;
                $steps[] = $this->step($at->subSeconds(20), 'tampered', $guest, 'in', $main, $tablet($k));
            }

            if ($guest->holder_user_id === $anna && ($foreign = $this->foreignTicket($context)) !== null) {
                $steps[] = $this->step($at->subMinute(), 'foreign', $foreign, 'in', $main, $tablet($k));
            }

            if (! $hasDay2 && ! $undone && ! $isPersona && $k >= 3) {
                $undone = true;
                $steps[] = $this->step($at, 'undo', $guest, 'in', $main, $tablet($k + 1));
                $at = $at->addSeconds(150);
            }

            $steps[] = $this->step($at, 'scan', $guest, 'in', $main, $tablet($k));

            // Left early and was checked out at the desk.
            if (! $consoleOut && ! $isPersona && ! $isOvernight && $k % 8 === 5) {
                $consoleOut = true;
                $steps[] = $this->step($day1->setTime(21, 30), 'console', $guest, 'out');
            }
        }

        foreach ($overnight as $k => $guest) {
            $steps[] = $this->step($this->between($day1->setTime(22, 0), $day1->setTime(23, 30), $k, count($overnight)), 'scan', $guest, 'out', $main, $tablet($k + 1));
        }

        $morning = [
            ...array_map(fn (Admission $guest): array => [$guest, $returnDoor], $back),
            ...array_map(fn (Admission $guest): array => [$guest, $main], $day2Arrivals),
        ];

        foreach ($morning as $k => [$guest, $door]) {
            $at = $this->between($day2From, $day2To, $k, count($morning));
            $doorTablet = $door === $main ? $tablet($k) : $this->tabletPicker($doors, $door)(0);

            if (! $undone && $door === $main) {
                $undone = true;
                $steps[] = $this->step($at, 'undo', $guest, 'in', $door, $doorTablet);
                $at = $at->addSeconds(150)->min($now->subSecond());
            }

            $steps[] = $this->step($at, 'scan', $guest, 'in', $door, $doorTablet);
        }

        // The crew comes in through its own door before the doors open.
        foreach ($crew->values() as $k => $member) {
            $steps[] = $this->step($this->between($day1->setTime(8, 0), $day1->setTime(9, 30), $k, $crew->count()), 'scan', $member, 'in', $crewDoor, $this->tabletPicker($doors, $crewDoor)(0));
        }

        return $steps;
    }

    /**
     * A past edition: the first day from ten, a few guests on the second;
     * some went home for the night and came back the next morning.
     *
     * @param  Doors  $doors
     * @param  Collection<int, Admission>  $guests
     * @param  Collection<int, Admission>  $crew
     * @return list<Step>
     */
    private function pastPlan(ShowcaseEvent $showcase, array $doors, Collection $guests, Collection $crew): array
    {
        $day1 = CarbonImmutable::instance($showcase->startsAt())->setTimezone($this->zone)->startOfDay();
        $day2 = $day1->addDay();
        $main = ShowcaseEntrance::MAIN_DOOR;
        $tablet = $this->tabletPicker($doors, $main);
        $longer = $showcase->stage === ShowcaseStage::Concluded;

        $day1Arrivals = [];
        $day2Arrivals = [];
        $overnight = [];

        foreach ($guests->values() as $i => $guest) {
            match (true) {
                $i % 10 === 9 => null,
                $longer && $i % 10 === 8 => $day2Arrivals[] = $guest,
                default => $day1Arrivals[] = $guest,
            };

            if ($longer && $i % 10 < 8 && $i % 6 === 0) {
                $overnight[] = $guest;
            }
        }

        $steps = [];
        $console = 0;

        foreach ($day1Arrivals as $k => $guest) {
            $at = $this->between($day1->setTime(10, 0), $day1->setTime($longer ? 20 : 18, 0), $k, count($day1Arrivals));
            $atDesk = $console < ($longer ? 2 : 1) && $k % 10 === 3 && ! in_array($guest, $overnight, true);
            $console += $atDesk ? 1 : 0;

            $steps[] = $atDesk
                ? $this->step($at, 'console', $guest)
                : $this->step($at, 'device', $guest, 'in', $main, $tablet($k));
        }

        foreach ($overnight as $k => $guest) {
            $steps[] = $this->step($this->between($day1->setTime(21, 0), $day1->setTime(23, 0), $k, count($overnight)), 'device', $guest, 'out', $main, $tablet($k + 1));
            $steps[] = $this->step($this->between($day2->setTime(9, 0), $day2->setTime(12, 0), $k, count($overnight)), 'device', $guest, 'in', $main, $tablet($k));
        }

        // Once per day: back at the door the same night, and refused.
        if ($overnight !== []) {
            $steps[] = $this->step($day1->setTime(23, 20), 'device', $overnight[0], 'in', $main, $tablet(0));
        }

        foreach ($day2Arrivals as $k => $guest) {
            $steps[] = $this->step($this->between($day2->setTime(10, 0), $day2->setTime(14, 0), $k, count($day2Arrivals)), 'device', $guest, 'in', $main, $tablet($k));
        }

        foreach ($crew->values() as $k => $member) {
            $steps[] = $this->step($this->between($day1->setTime(8, 30), $day1->setTime(9, 30), $k, $crew->count()), 'device', $member, 'in', $main, $tablet(0));
        }

        return $steps;
    }

    /**
     * @param  'scan'|'tampered'|'foreign'|'undo'|'device'|'console'  $kind
     * @param  'in'|'out'  $direction
     * @return Step
     */
    private function step(CarbonImmutable $at, string $kind, Admission $admission, string $direction = 'in', ?string $door = null, ?string $tablet = null): array
    {
        return ['at' => $at, 'seq' => $this->seq++, 'kind' => $kind, 'admission' => $admission, 'direction' => $direction, 'door' => $door, 'tablet' => $tablet];
    }

    /**
     * The door's tablets in turn, by label.
     *
     * @param  Doors  $doors
     * @return Closure(int): string
     */
    private function tabletPicker(array $doors, string $door): Closure
    {
        $labels = array_map(strval(...), array_keys($doors[$door]['tablets'] ?? []));

        return fn (int $i): string => $labels[$i % max(1, count($labels))] ?? '';
    }

    /**
     * @param  Doors  $doors
     */
    private function doorWithTablets(array $doors, string $door): ?string
    {
        return ($doors[$door]['tablets'] ?? []) === [] ? null : $door;
    }

    /**
     * @param  Step  $step
     * @param  Doors  $doors
     */
    private function run(array $step, ShowcaseContext $context, array $doors): void
    {
        $admission = $step['admission']->refresh();
        // An instant in the application's zone: a timestamp column stores the
        // wall clock it is handed, so a Berlin moment would land two hours late.
        $at = $step['at']->setTimezone((string) config('app.timezone', 'UTC'));
        $door = $step['door'] === null ? null : $doors[$step['door']];
        $checkpoint = $door['checkpoint'] ?? null;
        $device = $door === null || $step['tablet'] === null ? null : ($door['tablets'][$step['tablet']] ?? null);

        try {
            $this->perform($step, $context, $admission, $at, $checkpoint, $device);
        } catch (ConsoleCheckInRefusedException $refusal) {
            // The desk's own refusal (already in, checks unanswered): one
            // guest the desk turned away must not end the run.
            $context->note("admission: console check-in of {$admission->getKey()} refused: {$refusal->getMessage()}");
        }

        $seen = $device === null ? null : ($this->lastSeen[$device->getKey()] ?? null);

        if ($device !== null && ($seen === null || $at->greaterThan($seen))) {
            $this->lastSeen[$device->getKey()] = $at;
        }
    }

    /**
     * @param  Step  $step
     */
    private function perform(array $step, ShowcaseContext $context, Admission $admission, CarbonImmutable $at, ?Checkpoint $checkpoint, ?EntranceDevice $device): void
    {
        $direction = $step['direction'];
        $answers = fn (): array => $direction === 'in' ? $this->answers($admission, $at) : [];

        match ($step['kind']) {
            'scan' => $this->scan($context, $admission, $checkpoint, $device, $this->tokenFor($admission), $at, $direction),
            'tampered' => $this->scan($context, $admission, $checkpoint, $device, $this->tokenFor($admission).'x', $at, 'in'),
            'foreign' => $this->scan($context, $admission, $checkpoint, $device, $this->tokenFor($admission), $at, 'in', $this->eventId),
            'undo' => $this->scanAndUndo($context, $admission, $checkpoint, $device, $at),
            'device' => $device === null ? null : $context->as('admission')->dispatch(
                CheckInFromDevice::class,
                device: $device,
                admission: $admission,
                direction: $direction,
                conditionsChecked: $answers(),
                clientScanId: (string) Str::uuid(),
                operatorUserId: null,
                operatorLabel: self::DOOR_TEAM,
                at: $at,
            ),
            'console' => $context->as('admission')->dispatch(
                CheckInFromConsole::class,
                admission: $admission,
                eventId: $this->eventId,
                actorUserId: $context->persona(Persona::Hanna)->getKey(),
                direction: $direction,
                conditionsChecked: $answers(),
                at: $at,
            ),
        };
    }

    /**
     * One scan through the door's server half. `$eventId` is the door's
     * event: a ticket of another event is refused there (`wrong_event`).
     */
    private function scan(ShowcaseContext $context, Admission $admission, ?Checkpoint $checkpoint, ?EntranceDevice $device, string $token, CarbonImmutable $at, string $direction, ?string $eventId = null, ?string $scanId = null): CheckIn
    {
        [$operatorUserId, $operatorLabel] = $this->nameTag($context, $device);

        /** @var CheckIn */
        return $context->as('admission')->dispatch(
            RecordScan::class,
            token: $token,
            brandId: $admission->brand_id,
            eventId: $eventId ?? $admission->event_id,
            clientScanId: $scanId ?? (string) Str::uuid(),
            scannedAt: $at,
            checkpoint: $checkpoint,
            device: $device,
            direction: $direction,
            conditionsChecked: $direction === 'in' && $eventId === null ? $this->answers($admission, $at) : [],
            operatorUserId: $operatorUserId,
            operatorLabel: $operatorLabel,
        );
    }

    /**
     * The wrong guest's code, scanned and taken back from the tablet a minute
     * later — inside the five minutes of D-ENT-06, on both device clocks.
     */
    private function scanAndUndo(ShowcaseContext $context, Admission $admission, ?Checkpoint $checkpoint, ?EntranceDevice $device, CarbonImmutable $at): void
    {
        if ($device === null) {
            return;
        }

        $scanId = (string) Str::uuid();
        $this->scan($context, $admission, $checkpoint, $device, $this->tokenFor($admission), $at, 'in', scanId: $scanId);

        [$operatorUserId, $operatorLabel] = $this->nameTag($context, $device);

        $context->as('admission')->dispatch(CancelCheckIn::class, $device, [
            'client_cancel_id' => (string) Str::uuid(),
            'client_scan_id' => $scanId,
            'requested_at' => $at->addMinute()->toIso8601String(),
            'operator_user_id' => $operatorUserId,
            'operator_label' => $operatorLabel,
        ]);
    }

    /**
     * The crew's badges, printed by Hanna at the desk; the first one lost and
     * reprinted (the ledger says reprint, D-ADM-05).
     *
     * @param  Collection<int, Admission>  $crew
     */
    private function printCrewBadges(Collection $crew, ShowcaseContext $context): void
    {
        if ($crew->isEmpty()) {
            $context->note('admission: crew badges skipped, Floor\'s crew (accepted shifts) missing.');

            return;
        }

        $hanna = $context->persona(Persona::Hanna)->getKey();
        $printed = $crew->take(self::CREW_BADGES)->values();

        foreach ([...$printed->all(), $printed->first()] as $admission) {
            app(RecordBadgeIssuance::class)->handle($admission, BadgeMedium::A6, BadgeRoute::Console, null, $hanna);
        }
    }

    /**
     * The doors of the event with their paired, unrevoked tablets.
     *
     * @return Doors
     */
    private function doors(): array
    {
        $doors = [];
        $checkpoints = Checkpoint::query()
            ->where('event_id', $this->eventId)
            ->where('kind', CheckpointKind::Door->value)
            ->get();

        foreach ($checkpoints as $checkpoint) {
            $tablets = EntranceDevice::query()
                ->where('checkpoint_id', $checkpoint->getKey())
                ->whereNull('revoked_at')
                ->orderBy('label')
                ->get()
                ->keyBy('label')
                ->all();

            $doors[$checkpoint->name] = ['checkpoint' => $checkpoint, 'tablets' => $tablets];
        }

        return $doors;
    }

    private function calendar(): void
    {
        $profile = EntranceEventProfile::query()->where('event_id', $this->eventId)->first();
        $zone = EventSummary::query()->where('event_id', $this->eventId)->value('timezone');

        $this->zone = is_string($zone) && $zone !== '' ? $zone : ShowcaseStage::TIMEZONE;
        $this->days = [];

        foreach ($profile->days ?? [] as $day) {
            $this->days[$day['date']] = $day['day_id'];
        }
    }

    /**
     * Named guests (personas first) and the crew, both valid.
     *
     * @return array{Collection<int, Admission>, Collection<int, Admission>}
     */
    private function attendees(ShowcaseContext $context): array
    {
        $named = Admission::query()
            ->where('event_id', $this->eventId)
            ->whereNotNull('holder_user_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $personas = $this->personaIds($context);
        $first = fn (Admission $admission): int => in_array($admission->holder_user_id, $personas, true) ? 0 : 1;

        $guests = $named->whereNotNull('registration_id')->sortBy($first)->values();
        $crew = $named->whereNull('registration_id')->sortBy($first)->values();

        return [$guests, $crew];
    }

    /**
     * @return list<string>
     */
    private function personaIds(ShowcaseContext $context): array
    {
        return array_map(fn (Persona $persona): string => $context->persona($persona)->getKey(), Persona::cases());
    }

    /**
     * Anna's Vorverkauf ticket, else anybody's: shown at the live door by
     * mistake.
     */
    private function foreignTicket(ShowcaseContext $context): ?Admission
    {
        $presale = $context->event(ShowcaseStage::Presale);

        if ($presale === null) {
            return null;
        }

        $tickets = Admission::query()
            ->where('event_id', $presale->getKey())
            ->whereNotNull('holder_user_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->orderBy('id');

        return $tickets->clone()->where('holder_user_id', $context->persona(Persona::Anna)->getKey())->first()
            ?? $tickets->first();
    }

    /**
     * The door checks the ticket owes now, all answered: a wristband put on,
     * the bag looked into, the ID seen (`OwedChecks`, the console's and the
     * tablet's one list). Event-wide answers say so (`source: event`).
     *
     * @return list<array{key: string, outcome: string, source?: 'event'}>
     */
    private function answers(Admission $admission, CarbonInterface $at): array
    {
        $date = CarbonImmutable::instance($at)->setTimezone($this->zone)->format('Y-m-d');
        $answers = [];

        foreach (OwedChecks::for($admission, $this->days[$date] ?? null) as $check) {
            $answers[] = $check['source'] === 'event'
                ? ['key' => $check['key'], 'outcome' => 'confirmed', 'source' => 'event']
                : ['key' => $check['key'], 'outcome' => 'confirmed'];
        }

        return $answers;
    }

    /**
     * The read path (`current()`, never `rotate()`): the code the ticket page
     * shows, minted once on first use (`.ai/rules/tickets.md`).
     */
    private function tokenFor(Admission $admission): string
    {
        return $this->tokens[$admission->getKey()] ??= $this->issueToken->current($admission);
    }

    /**
     * Hanna works the first main-door tablet when she is crew at the event;
     * otherwise the tablet's free-text tag names the door team.
     *
     * @return array{string|null, string|null}
     */
    private function nameTag(ShowcaseContext $context, ?EntranceDevice $device): array
    {
        if ($device === null) {
            return [null, null];
        }

        $brandId = $context->brand()->getKey();

        if ($device->label === 'Einlass-Tablet 1') {
            $hanna = $this->attribution->resolve($brandId, $this->eventId, $context->persona(Persona::Hanna)->getKey(), null);

            if ($hanna['user_id'] !== null) {
                return [$hanna['user_id'], null];
            }
        }

        $tag = $this->attribution->resolve($brandId, $this->eventId, null, self::DOOR_TEAM);

        return [$tag['user_id'], $tag['label']];
    }

    /**
     * @param  Doors  $doors
     */
    private function stampLastSeen(array $doors): void
    {
        foreach ($doors as $door) {
            foreach ($door['tablets'] as $device) {
                $seen = $this->lastSeen[$device->getKey()] ?? null;

                if ($seen !== null) {
                    // The entrance API's middleware stamps this on every request
                    // (`EnsureEntranceDevice`); the seed scanned without one.
                    $device->forceFill(['last_seen_at' => $seen])->saveQuietly();
                }
            }
        }
    }

    /**
     * The `$index`-th of `$count` moments from `$from` to `$until`, evenly
     * spaced.
     */
    private function between(CarbonImmutable $from, CarbonImmutable $until, int $index, int $count): CarbonImmutable
    {
        $span = max(0, $until->getTimestamp() - $from->getTimestamp());

        return $from->addSeconds($count <= 1 ? 0 : intdiv($span * $index, $count - 1));
    }
}
