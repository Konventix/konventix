<?php

declare(strict_types=1);

use Konventix\Competition\Actions\CallToPlay;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Models\PlayCall;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Data\SendMessageRequest;

/*
 * Board design §7.4, §8.5. Four entrants, one member each; round 1 has two
 * matches with both sides known → four people, four notices. Sends are
 * recorded by a stand-in for Messaging's `SendMessage` — the shape
 * `CompetitionNoticesTest` uses, private to this file.
 *
 * `callTestStage()` takes no TestCase: a plain function helper cannot call a
 * protected TestCase method (`.ai/rules/tests.md`), so every `it()` below
 * establishes the brand and the module gate itself before calling it.
 */

/** @return ArrayObject<int, SendMessageRequest> */
function callTestRecorder(): ArrayObject
{
    $sent = new ArrayObject;

    app()->instance(SendMessage::class, new class($sent)
    {
        /** @param  ArrayObject<int, SendMessageRequest>  $sent */
        public function __construct(private ArrayObject $sent) {}

        /** @return list<mixed> */
        public function handle(SendMessageRequest $request): array
        {
            $this->sent->append($request);

            return [];
        }
    });

    return $sent;
}

/** @return list<string|null> */
function callTestRecipients(ArrayObject $sent): array
{
    return array_values(array_map(
        fn (SendMessageRequest $request): ?string => $request->recipientId,
        array_filter($sent->getArrayCopy(), fn (SendMessageRequest $request): bool => $request->templateKey === 'competition.call-to-play'),
    ));
}

function callTestStage(): array
{
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);

    return [competitionGeneratedStage($competition), $members];
}

it('sends one notice per person on the round\'s open matches and records the call', function (): void {
    $sent = callTestRecorder();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$stage, $members] = callTestStage();

    $addressed = app(CallToPlay::class)->handle($stage, '|1', null);
    $recipients = callTestRecipients($sent);
    sort($recipients);
    $expected = array_values($members);
    sort($expected);

    expect($addressed)->toBe(4)
        ->and($recipients)->toBe($expected)
        ->and(PlayCall::withoutBrandScope()->where('stage_id', $stage->id)->where('round', 1)->count())->toBe(1)
        ->and($sent[0]->payload->opponentName)->not->toBe('—');
});

it('refuses a second call for the same round inside fifteen minutes, not after', function (): void {
    callTestRecorder();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$stage] = callTestStage();

    $this->travelTo('2026-11-20 20:00:00');
    app(CallToPlay::class)->handle($stage, '|1', null);

    $this->travelTo('2026-11-20 20:14:00');
    expect(fn () => app(CallToPlay::class)->handle($stage, '|1', null))->toThrow(BoardWriteRefusedException::class);

    // The block-wide call is its own button with its own window.
    expect(app(CallToPlay::class)->handle($stage, null, null))->toBe(4);

    $this->travelTo('2026-11-20 20:16:00');
    expect(app(CallToPlay::class)->handle($stage, '|1', null))->toBe(4);
});

it('sends nothing with Competition off for the brand', function (): void {
    $sent = callTestRecorder();
    $this->withBrand();
    [$stage] = callTestStage();

    app(CallToPlay::class)->handle($stage, '|1', null);

    expect(callTestRecipients($sent))->toBe([]);
});

it('answers the console route with ManageSchedule only', function (): void {
    callTestRecorder();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$stage] = callTestStage();
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);

    $this->actingAs($viewer)->post("http://admin.tournaments.test/admin/competition-stages/{$stage->id}/call-to-play", ['roundKey' => '|1'])->assertForbidden();
    $this->actingAs($desk)->post("http://admin.tournaments.test/admin/competition-stages/{$stage->id}/call-to-play", ['roundKey' => '|1'])->assertSessionHasNoErrors();
    $this->actingAs($desk)->post("http://admin.tournaments.test/admin/competition-stages/{$stage->id}/call-to-play", ['roundKey' => '|1'])->assertSessionHasErrors('desk');
});
