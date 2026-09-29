<?php

declare(strict_types=1);

namespace Konventix\Competition\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Models\CompetitionPause;

/**
 * @extends Factory<CompetitionPause>
 */
class CompetitionPauseFactory extends Factory
{
    protected $model = CompetitionPause::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => (string) Str::ulid(),
            'label' => 'Night',
            'starts_at' => '2026-11-21 01:00:00',
            'ends_at' => '2026-11-21 08:00:00',
            'kind' => PauseKind::Slow,
            'slow_factor' => '0.30',
            'agenda_item_id' => null,
        ];
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => ['event_id' => $eventId]);
    }

    public function stop(string $startsAt, string $endsAt): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => PauseKind::Stop, 'slow_factor' => null, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
        ]);
    }
}
