<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\DeletePause;
use Konventix\Competition\Actions\UpdatePause;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Event\Events\EventConcluded;

function pauseTestData(array $overrides = []): PauseData
{
    return PauseData::validateAndCreate([
        'label' => 'Night',
        'startsAt' => '2026-11-21T02:00:00+01:00',
        'endsAt' => '2026-11-21T09:00:00+01:00',
        'kind' => 'slow',
        'slowFactor' => 0.3,
        ...$overrides,
    ]);
}

it('creates, updates and deletes a hand-entered pause and tells the board each time', function (): void {
    $brand = $this->withBrand();
    Event::fake([BoardInputChanged::class]);
    $eventId = competitionPublicEvent($brand->getKey());

    $pause = app(CreatePause::class)->handle($brand->getKey(), $eventId, pauseTestData());

    expect($pause->kind)->toBe(PauseKind::Slow)
        ->and((float) $pause->slow_factor)->toBe(0.3)
        ->and($pause->starts_at->toIso8601String())->toBe('2026-11-21T01:00:00+00:00');

    $pause = app(UpdatePause::class)->handle($pause, pauseTestData(['kind' => 'stop', 'slowFactor' => null, 'label' => 'Quiz']));

    expect($pause->kind)->toBe(PauseKind::Stop)->and($pause->slow_factor)->toBeNull();

    app(DeletePause::class)->handle($pause);

    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0);
    Event::assertDispatchedTimes(BoardInputChanged::class, 3);
});

it('refuses a slow pause without a factor, a factor out of range, and an end before the start', function (): void {
    expect(fn () => pauseTestData(['slowFactor' => null]))->toThrow(ValidationException::class)
        ->and(fn () => pauseTestData(['slowFactor' => 0.99]))->toThrow(ValidationException::class)
        ->and(fn () => pauseTestData(['endsAt' => '2026-11-21T01:00:00+01:00']))->toThrow(ValidationException::class);
});

it('refuses to edit or delete a pause Agenda owns', function (): void {
    $brand = $this->withBrand();
    $pause = CompetitionPause::factory()->create(['agenda_item_id' => (string) Str::ulid()]);

    expect(fn () => app(UpdatePause::class)->handle($pause, pauseTestData()))->toThrow(BoardWriteRefusedException::class)
        ->and(fn () => app(DeletePause::class)->handle($pause))->toThrow(BoardWriteRefusedException::class);
});

it('words the board refusals as catalog lines without ids (#375)', function (): void {
    $messages = [
        BoardWriteRefusedException::eventOver()->getMessage(),
        BoardWriteRefusedException::agendaOwnsPause()->getMessage(),
        BoardWriteRefusedException::calledTooRecently(1)->getMessage(),
        BoardWriteRefusedException::calledTooRecently(4)->getMessage(),
    ];

    foreach ($messages as $message) {
        expect($message)->not->toMatch('/[0-9A-HJKMNP-TV-Z]{26}/');
    }

    app()->setLocale('de');

    expect(BoardWriteRefusedException::eventOver()->getMessage())->toBe('Diese Veranstaltung ist vorbei; ihre Pausen lassen sich nicht mehr ändern.')
        ->and(BoardWriteRefusedException::calledTooRecently(4)->getMessage())->toContain('4 Minuten');
});

it('refuses a pause for an event that is over', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-11-23T10:00:00+00:00'));

    expect(fn () => app(CreatePause::class)->handle($brand->getKey(), $eventId, pauseTestData()))
        ->toThrow(BoardWriteRefusedException::class);
});

it('holds the window check in the database as well', function (): void {
    $this->withBrand();

    expect(fn () => CompetitionPause::factory()->create([
        'starts_at' => '2026-11-21 02:00:00',
        'ends_at' => '2026-11-21 02:00:00',
    ]))->toThrow(QueryException::class);
});
