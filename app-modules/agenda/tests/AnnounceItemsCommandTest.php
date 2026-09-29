<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Str;
use Konventix\Agenda\Enums\CompetitionPauseFlag;
use Konventix\Agenda\Events\AgendaItemAnnounced;
use Konventix\Agenda\Models\AgendaItem;

it('restates every item once, published or not, with its pause flag', function (): void {
    $this->withBrand();
    EventBus::fake([AgendaItemAnnounced::class]);
    $eventId = (string) Str::ulid();

    AgendaItem::factory()->forEvent($eventId)->published()->create([
        'title' => 'Quiz', 'competition_pause' => CompetitionPauseFlag::Stop,
    ]);
    AgendaItem::factory()->forEvent($eventId)->create(['title' => 'Draft']);
    AgendaItem::factory()->forEvent($eventId)->cancelled()->create(['title' => 'Gone']);

    Artisan::call('agenda:announce-items');

    EventBus::assertDispatchedTimes(AgendaItemAnnounced::class, 3);
    EventBus::assertDispatched(AgendaItemAnnounced::class, fn (AgendaItemAnnounced $e): bool => $e->title === 'Quiz' && $e->published && $e->competitionPause === 'stop');
    EventBus::assertDispatched(AgendaItemAnnounced::class, fn (AgendaItemAnnounced $e): bool => $e->title === 'Draft' && ! $e->published);
    EventBus::assertDispatched(AgendaItemAnnounced::class, fn (AgendaItemAnnounced $e): bool => $e->title === 'Gone' && ! $e->published);
});
