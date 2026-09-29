<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Agenda\Actions\PublishAgendaItem;
use Konventix\Agenda\Actions\SaveAgendaItem;
use Konventix\Agenda\Data\AgendaItemData;
use Konventix\Agenda\Events\AgendaItemPublished;
use Konventix\Agenda\Events\AgendaItemRescheduled;

it('carries the pause flag on publish', function (): void {
    $brand = $this->withBrand();
    EventBus::fake([AgendaItemPublished::class]);
    $eventId = (string) Str::ulid();

    $item = app(SaveAgendaItem::class)->handle($eventId, $brand->getKey(), agendaItemData([
        'title' => 'Quiz', 'competitionPause' => 'stop',
    ]));
    app(PublishAgendaItem::class)->handle($item);

    EventBus::assertDispatched(AgendaItemPublished::class, fn (AgendaItemPublished $e): bool => $e->competitionPause === 'stop'
        && $e->competitionPauseFactor === null
        && $e->title === 'Quiz');
});

it('announces a flag change on a published item even when the times stay', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $item = app(SaveAgendaItem::class)->handle($eventId, $brand->getKey(), agendaItemData(['title' => 'Night']));
    app(PublishAgendaItem::class)->handle($item);
    EventBus::fake([AgendaItemRescheduled::class]);

    app(SaveAgendaItem::class)->handle($eventId, $brand->getKey(), agendaItemData([
        'title' => 'Night', 'competitionPause' => 'slow', 'competitionPauseFactor' => 0.3,
    ]), $item->refresh());

    EventBus::assertDispatched(AgendaItemRescheduled::class, fn (AgendaItemRescheduled $e): bool => $e->competitionPause === 'slow'
        && $e->competitionPauseFactor === 0.3
        && $e->title === 'Night');
});

it('refuses the flag on an item without both times, and a slow flag without its pace', function (): void {
    $brand = $this->withBrand();

    expect(fn () => app(SaveAgendaItem::class)->handle((string) Str::ulid(), $brand->getKey(), agendaItemData([
        'endsAt' => null, 'competitionPause' => 'stop',
    ])))->toThrow(ValidationException::class);

    expect(fn () => AgendaItemData::validateAndCreate([
        'id' => null, 'title' => 'Night', 'description' => null, 'trackId' => null, 'locationId' => null,
        'locationNote' => null, 'speaker' => null,
        'startsAt' => '2026-11-21T01:00:00+01:00', 'endsAt' => '2026-11-21T08:00:00+01:00',
        'competitionPause' => 'slow', 'competitionPauseFactor' => null,
    ]))->toThrow(ValidationException::class);
});
