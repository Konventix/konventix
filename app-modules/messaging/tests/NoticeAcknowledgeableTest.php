<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Konventix\Messaging\Actions\AcknowledgeNotice;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Notices\NoticeLinks;
use Konventix\Messaging\Notices\NoticeStates;
use Konventix\Messaging\Notices\NoticeType;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/*
 * D-NTF-04's opt-out (#649 AP4): a type whose subject keeps reactions of its
 * own (Support's request notices) is declared `acknowledgeable: false`, and
 * then Messaging offers no "acknowledge" anywhere — no link in the mail, no
 * button in the inbox or on the timeline — and `AcknowledgeNotice` refuses
 * it, by a person or through a link. Its chain stops on the subject's own
 * reaction alone.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    app(NoticeTypeRegistry::class)->register(new NoticeType(
        key: 'messaging-test.own-reaction',
        label: 'Test with its own reaction',
        topicKey: 'messaging-test.incidents',
        templateKey: 'messaging-test.incident-notice',
        subjectType: 'messaging-test.thing',
        acknowledgeable: false,
    ));
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.no-ack.test'])->save();
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $this->deskA = messagingNoticeDesk($this->brand->id, 'Desk A');
    $this->deskB = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$this->deskA->id], type: 'messaging-test.own-reaction');
    messagingChainStage($this->operator->getKey(), 2, [$this->deskB->id], delay: 30, pause: false, type: 'messaging-test.own-reaction');
    messagingRaiseNotice($this->brand->id, type: 'messaging-test.own-reaction');
    $this->notice = Notice::query()->sole();
});

it('defaults to acknowledgeable', function (): void {
    expect(app(NoticeTypeRegistry::class)->get('messaging-test.incident')->acknowledgeable)->toBeTrue()
        ->and(app(NoticeTypeRegistry::class)->get('messaging-test.own-reaction')->acknowledgeable)->toBeFalse();
});

it('sends the mail without an acknowledgement link', function (): void {
    $mail = DB::table('messaging_messages')->where('recipient_id', $this->deskA->id)->where('channel', 'mail')->sole();
    $html = collect(Mail::mailer()->getSymfonyTransport()->messages())
        ->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getHtmlBody())
        ->implode("\n");

    expect(json_decode((string) $mail->payload, true))->not->toHaveKey('acknowledgeUrl')
        ->and($html)->toContain('Incident thing-1')
        ->and($html)->not->toContain('/acknowledge/')
        ->and($html)->not->toContain('Acknowledge: I am taking care of it');
});

it('offers no button in the inbox or on the timeline', function (): void {
    $feed = $this->actingAs($this->deskA)->getJson('http://admin.no-ack.test/notifications/feed')->assertOk();
    $timeline = app(NoticeStates::class)->timelinesOf('messaging-test.thing', 'thing-1', $this->deskA->id);

    expect($feed->json('notifications.0.notice.id'))->toBe($this->notice->id)
        ->and($feed->json('notifications.0.notice.canAcknowledge'))->toBeFalse()
        ->and($timeline[0]->state->canAcknowledge)->toBeFalse();
});

it('refuses an acknowledgement from the inbox, the timeline and a signed link, and the chain goes on', function (): void {
    $row = InboxNotification::withoutBrandScope()->where('recipient_id', $this->deskA->id)->sole();

    $this->actingAs($this->deskA)->postJson('http://admin.no-ack.test/notifications/'.$row->id.'/acknowledge')->assertForbidden();
    $this->actingAs($this->deskA)->post('http://admin.no-ack.test/notices/'.$this->notice->id.'/acknowledge')->assertForbidden();

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('messaging:acknowledge-link'))
        ->dispatch(AcknowledgeNotice::class, $this->notice, $this->deskA->id, 'mail'))->toThrow(AuthorizationDenied::class);

    // Even a link minted by hand (none is ever sent) acknowledges nothing.
    $link = app(NoticeLinks::class)->acknowledgeUrl($this->notice, $this->deskA->id, $this->brand->id);
    $storeUrl = 'http://admin.no-ack.test'.$this->get($link)->viewData('page')['props']['acknowledgeUrl'];
    $this->post($storeUrl)->assertForbidden();

    expect($this->notice->refresh()->acknowledged_at)->toBeNull();

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced')->assertSuccessful();

    expect($this->notice->refresh()->stage_reached)->toBe(2);
});

it('still stops on the subject\'s own reaction', function (): void {
    MessagingTestNoticeSubject::$reacted['thing-1'] = true;

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('0 notice(s) advanced')->assertSuccessful();

    expect($this->notice->refresh()->stage_reached)->toBe(1)
        ->and($this->notice->next_stage_at)->toBeNull();
});
