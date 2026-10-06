<?php

declare(strict_types=1);

namespace Konventix\Community\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Community\Models\EventSummary;
use Konventix\Community\Models\Room;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * @extends Factory<Room>
 */
class RoomFactory extends Factory
{
    /** @var class-string<Room> */
    protected $model = Room::class;

    /**
     * No `brand_id` here on purpose: `BelongsToBrand` stamps it from the
     * resolved brand context. `subject_id` is a plain ULID (ADR-0014) — a
     * caller arranging a room for a real event overrides it with that
     * event's id.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subject_type' => RoomSubjectKind::Event,
            'subject_id' => (string) Str::ulid(),
            // An event room's clock is its own event (spec A7.4); the
            // closure sees the caller's overrides, so a test that names the
            // subject gets the matching event. Other kinds get none unless
            // the test says so.
            'event_id' => static fn (array $attributes): ?string => (
                $attributes['subject_type'] instanceof RoomSubjectKind
                    ? $attributes['subject_type']
                    : RoomSubjectKind::from((string) $attributes['subject_type'])
            ) === RoomSubjectKind::Event ? (string) $attributes['subject_id'] : null,
        ];
    }

    /**
     * An event room is only ever created for an event Community knows
     * (`EventRoomSubject::exists()`), so a room arranged for an event gets
     * that event's summary too, unless the test announced it already.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Room $room): void {
            if ($room->subject_type !== RoomSubjectKind::Event) {
                return;
            }

            $summary = EventSummary::withoutBrandScope()
                ->where('brand_id', $room->brand_id)
                ->where('event_id', $room->subject_id)
                ->first() ?? new EventSummary(['event_id' => $room->subject_id]);

            $summary->forceFill(['brand_id' => $room->brand_id])->save();
        });
    }
}
