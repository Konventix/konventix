<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * What an event form submits, read the same way by the operator console and
 * the token API (#750): both reach `CreateEvent` and `UpdateEventDetails`
 * with one wall-clock format and one shape of days, so a client cannot
 * store what the console refuses.
 */
trait ReadsEventForm
{
    /**
     * #404: the admin form speaks one format, the wall clock its date and time
     * fields produce, and refuses anything else rather than guessing at it
     * ("20.12.2026 6PM", "2026/20/12 18:00"). The token API's create and update
     * read the same format, in the event's own timezone (its imports are the
     * lenient path, ISO instants). A bare `H:i` gets its seconds
     * (`H:i:00`) before it reaches the Actions, because `UpdateEventDetails`
     * compares strings to decide an event was rescheduled.
     *
     * @return array<string, mixed>
     */
    protected function wallClockPayload(Request $request): array
    {
        $wallClock = $request->validate([
            'startsAt' => ['required', 'date_format:Y-m-d H:i:s,Y-m-d H:i'],
            'endsAt' => ['required', 'date_format:Y-m-d H:i:s,Y-m-d H:i'],
        ]);

        return [
            ...$request->all(),
            // map-ok: request normalisation, not a response
            ...array_map(
                fn (string $value): string => strlen($value) === 16 ? "{$value}:00" : $value,
                $wallClock,
            ),
        ];
    }

    /**
     * `day_ends_at` is `HH:MM` on a 24-hour clock, exactly what
     * `<input type="time">` submits (D-HUB-01); anything else is refused
     * here rather than stored and misread by the hub's clock.
     *
     * @return list<array{date: string, label: string|null, day_ends_at: string|null}>
     */
    protected function validatedDays(Request $request): array
    {
        $validated = $request->validate([
            'days' => ['array'],
            'days.*.date' => ['required', 'date_format:Y-m-d'],
            'days.*.label' => ['nullable', 'string', 'max:255'],
            'days.*.day_ends_at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]);

        // map-ok: request normalisation, not a response
        return array_values(array_map(
            fn (array $day): array => [
                'date' => $day['date'],
                'label' => $day['label'] ?? null,
                'day_ends_at' => $day['day_ends_at'] ?? null,
            ],
            $validated['days'] ?? [],
        ));
    }
}
