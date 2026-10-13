<?php

declare(strict_types=1);

use Konventix\Agenda\Models\AgendaItem;

it('serves a warm programme without reading items or tracks and sees an edit at once', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('agenda', $brand);
    $event = agendaPublishedEvent($brand);
    $item = agendaPublishedItem($event->getKey(), 'Opening', '2026-11-20T13:00:00Z', '2026-11-20T14:00:00Z');
    $url = "/events/{$event->slug}/programm";

    $this->get($url)->assertOk();

    $this->app->forgetScopedInstances();
    $warm = queryBudgetQueries(fn () => $this->get($url)->assertOk());
    expect(array_filter($warm, fn (string $q): bool => str_contains($q, '"agenda_items"')))->toHaveCount(0);

    $item->update(['title' => 'Keynote']);

    $this->app->forgetScopedInstances();
    $this->get($url)->assertInertia(fn ($page) => $page->where('days.0.untracked.0.title', 'Keynote'));
});

it('sees a newly created item at once', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('agenda', $brand);
    $event = agendaPublishedEvent($brand);
    agendaPublishedItem($event->getKey(), 'Opening', '2026-11-20T13:00:00Z', '2026-11-20T14:00:00Z');
    $url = "/events/{$event->slug}/programm";

    $this->get($url)->assertInertia(fn ($page) => $page->has('days', 1));

    agendaPublishedItem($event->getKey(), 'Closing', '2026-11-21T13:00:00Z', '2026-11-21T14:00:00Z');

    $this->app->forgetScopedInstances();
    $this->get($url)->assertInertia(fn ($page) => $page->has('days', 2));
    expect(AgendaItem::query()->count())->toBe(2);
});
