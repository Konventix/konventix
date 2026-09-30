<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Carbon\CarbonInterface;
use Konventix\Admission\Actions\EvaluateAdmissionValidity;
use Konventix\Admission\Exceptions\ConsoleCheckInRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceEventProfile;

/**
 * Validates the door-check answers of a manual check-in against what the
 * ticket owes (`OwedChecks`) and tags each with its source. The one rule set
 * behind the console (`CheckInFromConsole`) and the device search path
 * (`CheckInFromDevice`), so neither can drift from the other.
 */
final class DoorCheckAnswers
{
    public function __construct(
        private readonly EvaluateAdmissionValidity $evaluateValidity,
    ) {}

    /**
     * The answers, checked against what the ticket owes on the day the
     * check-in lands on. A check-out owes nothing, so any answer to one is an
     * unknown key.
     *
     * A ticket the core is about to refuse owes nothing either (Task 3 review
     * M2): when no event day covers the moment, or the admission fails
     * validity (revoked, outside its window), the answers are not asked for
     * and not checked, and the core writes the door's own rejection —
     * `outside_event_day` or `admission_not_valid` — rather than the console
     * asking for a document it would then refuse anyway. A rejected row
     * never carries answers, so nothing is lost by dropping them.
     *
     * `$strictSource` is the device's reading: an answer must name its source
     * the way the server knows it (`event` for an event check, none for a
     * ticket condition), where the console dialog sends none at all and the
     * server's own knowledge decides.
     *
     * @param  list<array{key: string, outcome: string, source?: string|null}>  $conditionsChecked
     * @return list<array{key: string, outcome: string, source?: 'type'|'event'}>
     */
    public function resolve(Admission $admission, string $brandId, string $eventId, string $direction, array $conditionsChecked, CarbonInterface $at, bool $strictSource = false): array
    {
        $owed = [];

        if ($direction === 'in') {
            $profile = EntranceEventProfile::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->first();

            $dayId = $profile?->dayCovering($at)['day_id'] ?? null;
            $outsideEveryDay = $profile !== null && ($profile->days ?? []) !== [] && $dayId === null;

            if ($outsideEveryDay || ! $this->evaluateValidity->handle($admission, $at)) {
                return [];
            }

            $owed = OwedChecks::for($admission, $dayId);
        }

        $owedByKey = [];

        foreach ($owed as $check) {
            if (isset($owedByKey[$check['key']])) {
                throw ConsoleCheckInRefusedException::checksShareKey();
            }

            $owedByKey[$check['key']] = $check;
        }

        $answers = [];

        foreach ($conditionsChecked as $answer) {
            $key = $answer['key'];
            $outcome = $answer['outcome'];

            if (! isset($owedByKey[$key])
                || array_key_exists($key, $answers)
                || ! in_array($outcome, OwedDoorChecks::OUTCOMES, true)
                || $this->contradictsSource($answer['source'] ?? null, $owedByKey[$key]['source'], $strictSource)) {
                throw ConsoleCheckInRefusedException::checksInvalid();
            }

            // Type answers keep the ADR-0066 `{key, outcome}` shape; event-wide
            // answers say where they came from. The source is the server's own
            // knowledge of the key, never the client's claim.
            $answers[$key] = $owedByKey[$key]['source'] === 'event'
                ? ['key' => $key, 'outcome' => $outcome, 'source' => 'event']
                : ['key' => $key, 'outcome' => $outcome];
        }

        $unanswered = array_values(array_filter(
            $owed,
            static fn (array $check): bool => ! array_key_exists($check['key'], $answers),
        ));

        if ($unanswered !== []) {
            throw ConsoleCheckInRefusedException::checksUnanswered(array_column($unanswered, 'label'));
        }

        return array_values($answers);
    }

    private function contradictsSource(?string $claimed, string $actual, bool $strict): bool
    {
        if ($claimed !== null && $claimed !== $actual) {
            return true;
        }

        return $strict && $actual === 'event' && $claimed === null;
    }
}
