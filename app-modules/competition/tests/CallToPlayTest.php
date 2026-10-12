<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Actions\CallToPlay;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Models\PlayCall;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Templates\TemplateRenderer;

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

    // Shown to the desk (#375): a catalog line with the minutes left, no id.
    $refusal = null;

    try {
        app(CallToPlay::class)->handle($stage, '|1', null);
    } catch (BoardWriteRefusedException $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(BoardWriteRefusedException::class)
        ->and($refusal?->getMessage())->toContain('1 minute')->not->toMatch('/[0-9A-HJKMNP-TV-Z]{26}/');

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

/*
 * I1 (final review): the label used to be resolved with `__()` at the
 * moment the desk pressed the button, in the desk's own locale — a German
 * console calling for an English participant, or the reverse, sent the
 * wrong language. The payload now carries `bracketLabel`/`roundLabel` as
 * catalog keys (`EntrantNoticeData`), and the template resolves each in the
 * recipient's own locale (`TemplateRenderer`'s `Locales::within()`). The
 * ambient app locale is deliberately set to the *other* language before
 * each render, so a pass here cannot be explained by an accidental match.
 */
it('renders the round and bracket label in the recipient\'s own locale, not the acting request\'s', function (): void {
    $brand = $this->withBrand();

    $payload = new EntrantNoticeData(
        competitionName: 'Counter-Strike 2 — 5v5',
        teamName: 'Die Kellerkinder',
        detail: '',
        bracketLabel: 'Losers',
        bracketLabelParams: [],
        roundLabel: 'Round :round',
        roundLabelParams: ['round' => '2'],
        opponentName: 'Die Dachbodenbande',
    );

    $renderer = app(TemplateRenderer::class);

    app()->setLocale('en');
    $german = $renderer->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        recipientId: null,
        recipientEmail: 'de@example.test',
        recipientLocale: 'de',
        templateKey: 'competition.call-to-play',
        payload: $payload,
        channel: 'mail',
    ));

    app()->setLocale('de');
    $english = $renderer->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        recipientId: null,
        recipientEmail: 'en@example.test',
        recipientLocale: 'en',
        templateKey: 'competition.call-to-play',
        payload: $payload,
        channel: 'mail',
    ));

    expect($german->body)->toContain('Loser-Bracket')
        ->toContain('Runde 2')
        ->not->toContain('Round 2')
        ->and($english->body)->toContain('Losers')
        ->toContain('Round 2')
        ->not->toContain('Runde');
});

/*
 * I2, ruling P9: a block call used to address every open match of every
 * round at once. Four entrants in a round robin play three rounds each —
 * an unfixed block call would send twelve notices instead of four.
 */
it('sends exactly one notice per person on a round-robin block call, not one per round', function (): void {
    $sent = callTestRecorder();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition, 'round_robin');

    $addressed = app(CallToPlay::class)->handle($stage, null, null);
    $recipients = callTestRecipients($sent);
    $expected = array_values($members);
    sort($recipients);
    sort($expected);

    expect($addressed)->toBe(4)
        ->and(count($recipients))->toBe(4)
        ->and($recipients)->toBe($expected);
});

it('neither counts nor locks the window for a call that reaches nobody (#375)', function (): void {
    $sent = callTestRecorder();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$stage] = callTestStage();

    // Round 2 is the final of a four-field bracket: neither side is known yet.
    expect(app(CallToPlay::class)->handle($stage, '|2', null))->toBe(0)
        ->and(callTestRecipients($sent))->toBe([])
        ->and(PlayCall::withoutBrandScope()->where('stage_id', $stage->id)->count())->toBe(0);

    // Nothing was written, so nothing is locked: the same scope again, and
    // round 1 once it has somebody to call, both go through at once.
    expect(app(CallToPlay::class)->handle($stage, '|2', null))->toBe(0)
        ->and(app(CallToPlay::class)->handle($stage, '|1', null))->toBe(4)
        ->and(PlayCall::withoutBrandScope()->where('stage_id', $stage->id)->count())->toBe(1);
});
