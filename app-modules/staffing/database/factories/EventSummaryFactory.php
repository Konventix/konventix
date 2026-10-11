<?php

declare(strict_types=1);

namespace Konventix\Staffing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Staffing\Models\EventSummary;

/**
 * @extends Factory<EventSummary>
 */
class EventSummaryFactory extends Factory
{
    /** @var class-string<EventSummary> */
    protected $model = EventSummary::class;

    /**
     * Fri 20 Nov 15:00 to Sun 22 Nov 11:00 (stored as given, UTC) in
     * Europe/Berlin, two programme days. No `brand_id`: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = Str::lower(Str::random(8));

        return [
            'event_id' => (string) Str::ulid(),
            'slug' => $slug,
            'name' => 'Event '.$slug,
            'timezone' => 'Europe/Berlin',
            'starts_at' => '2026-11-20 15:00:00',
            'ends_at' => '2026-11-22 11:00:00',
            'state' => 'published',
            'days' => [
                ['day_id' => (string) Str::ulid(), 'date' => '2026-11-20', 'sequence' => 1, 'label' => null],
                ['day_id' => (string) Str::ulid(), 'date' => '2026-11-21', 'sequence' => 2, 'label' => null],
            ],
        ];
    }
}
