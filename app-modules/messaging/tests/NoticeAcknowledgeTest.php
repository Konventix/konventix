<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Messaging\Actions\AcknowledgeNotice;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Notices\NoticeLinks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Spatie\Permission\PermissionRegistrar;

/*
 * Acknowledging a notice (#649 AP3, D-NTF-04): from the inbox, from the
 * timeline and from the mail's signed link. The first acknowledgement wins,
 * stops the chain and is what every other recipient sees.
 *
 * No `Queue::fake()` here: the sends run, so the in-app rows exist and the
 * inbox can be read. The pretend module is `messagingNoticeFixtures()`.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.ack.test'])->save();
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $this->deskA = messagingNoticeDesk($this->brand->id, 'Desk A');
    $this->deskB = messagingNoticeDesk($this->brand->id, 'Desk B');
    $this->deskC = messagingNoticeDesk($this->brand->id, 'Desk C');
    messagingChainStage($this->operator->getKey(), 1, [$this->deskA->id, $this->deskB->id]);
    messagingChainStage($this->operator->getKey(), 2, [$this->deskC->id], delay: 30, pause: false);
    messagingRaiseNotice($this->brand->id);
    $this->notice = Notice::query()->sole();
});

function messagingInboxRowOf(string $userId): InboxNotification
{
    return InboxNotification::withoutBrandScope()->where('recipient_id', $userId)->sole();
}

function messagingAckLinkFor(Notice $notice, string $userId): string
{
    return app(NoticeLinks::class)->acknowledgeUrl($notice, $userId, $notice->brand_id);
}

it('acknowledges from the inbox, stops the next stage, and shows the others who did', function (): void {
    $this->actingAs($this->deskA)
        ->postJson('http://admin.ack.test/notifications/'.messagingInboxRowOf($this->deskA->id)->id.'/acknowledge')
        ->assertOk()
        ->assertJsonPath('notice.acknowledgedBy', $this->deskA->name)
        ->assertJsonPath('notice.canAcknowledge', false);

    expect($this->notice->refresh()->acknowledged_by_user_id)->toBe($this->deskA->id)
        ->and($this->notice->next_stage_at)->toBeNull();

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('0 notice(s) advanced')->assertSuccessful();

    expect(NoticeStageRun::query()->count())->toBe(1);

    $feed = $this->actingAs($this->deskB)->getJson('http://admin.ack.test/notifications/feed')->assertOk();

    expect($feed->json('notifications.0.notice.acknowledgedBy'))->toBe($this->deskA->name)
        ->and($feed->json('notifications.0.notice.acknowledgedAt'))->toBe('2026-10-14T10:00:00+00:00')
        ->and($feed->json('notifications.0.notice.canAcknowledge'))->toBeFalse();
});

it('offers the button to a recipient while nobody has acknowledged', function (): void {
    $feed = $this->actingAs($this->deskB)->getJson('http://admin.ack.test/notifications/feed')->assertOk();

    expect($feed->json('notifications.0.notice.id'))->toBe($this->notice->id)
        ->and($feed->json('notifications.0.notice.acknowledgedAt'))->toBeNull()
        ->and($feed->json('notifications.0.notice.canAcknowledge'))->toBeTrue();
});

it('lets only the first acknowledgement count, even for a caller holding a stale row (race)', function (): void {
    $staleForB = Notice::query()->findOrFail($this->notice->id);
    $dispatcher = app(ActionDispatcher::class);

    $first = $dispatcher->as(Actor::system('messaging:test'))->dispatch(AcknowledgeNotice::class, $this->notice, $this->deskA->id, 'inbox');
    $this->travelTo(now()->addMinute());
    $second = $dispatcher->as(Actor::system('messaging:test'))->dispatch(AcknowledgeNotice::class, $staleForB, $this->deskB->id, 'mail');

    expect($first->acknowledged_by_user_id)->toBe($this->deskA->id)
        ->and($second->acknowledged_by_user_id)->toBe($this->deskA->id)
        ->and($second->acknowledged_at->toIso8601String())->toBe('2026-10-14T10:00:00+00:00')
        ->and(AuditLogEntry::query()->where('action', 'messaging.notice.acknowledged')->count())->toBe(1);

    $entry = AuditLogEntry::query()->where('action', 'messaging.notice.acknowledged')->sole();

    expect($entry->actor_type)->toBe('user')
        ->and($entry->actor_id)->toBe($this->deskA->id)
        ->and($entry->context['via'])->toBe('inbox');
});

it('acknowledges from the timeline for the signed-in viewer', function (): void {
    $this->actingAs($this->deskB)
        ->from('http://admin.ack.test/somewhere')
        ->post('http://admin.ack.test/notices/'.$this->notice->id.'/acknowledge')
        ->assertRedirect('http://admin.ack.test/somewhere');

    expect($this->notice->refresh()->acknowledged_by_user_id)->toBe($this->deskB->id);
});

it('refuses somebody who cannot see the subject', function (): void {
    $outsider = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Outsider');

    $this->actingAs($outsider)
        ->post('http://admin.ack.test/notices/'.$this->notice->id.'/acknowledge')
        ->assertForbidden();

    expect($this->notice->refresh()->acknowledged_at)->toBeNull();
});

it('refuses a person acknowledging in somebody else’s name', function (): void {
    $this->actingAs($this->deskB);

    expect(fn () => app(ActionDispatcher::class)->dispatch(AcknowledgeNotice::class, $this->notice, $this->deskA->id))
        ->toThrow(AuthorizationDenied::class);
});

it('does not acknowledge somebody else’s inbox row', function (): void {
    $this->actingAs($this->deskB)
        ->postJson('http://admin.ack.test/notifications/'.messagingInboxRowOf($this->deskA->id)->id.'/acknowledge')
        ->assertNotFound();

    expect($this->notice->refresh()->acknowledged_at)->toBeNull();
});

describe('the signed link in the mail', function (): void {
    it('carries a working link per recipient in the sent payload', function (): void {
        $mail = DB::table('messaging_messages')
            ->where('recipient_id', $this->deskA->id)
            ->where('channel', 'mail')
            ->sole();

        expect(json_decode((string) $mail->payload, true)['acknowledgeUrl'])
            ->toStartWith('http://admin.ack.test/notices/'.$this->notice->id.'/acknowledge/'.$this->deskA->id.'?');
    });

    it('prints the link in the mail itself, whatever the module\'s template says', function (): void {
        $mails = collect(Mail::mailer()->getSymfonyTransport()->messages())
            ->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getHtmlBody());
        $deskAMail = $mails->first(fn (string $html): bool => str_contains($html, '/acknowledge/'.$this->deskA->id.'?'));

        expect($mails)->toHaveCount(2)
            ->and($deskAMail)->not->toBeNull()
            ->and($deskAMail)->toContain('Acknowledge: I am taking care of it');
    });

    it('shows the notice and the button without a session, and acknowledges nothing by opening', function (): void {
        $this->get(messagingAckLinkFor($this->notice, $this->deskA->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('notices/Acknowledge')
                ->where('notice.title', 'Incident thing-1')
                ->where('notice.type', 'Test incident')
                ->where('state.canAcknowledge', true)
                ->where('state.acknowledgedAt', null)
                ->where('acknowledgeUrl', fn (string $url): bool => str_starts_with($url, '/notices/'.$this->notice->id.'/acknowledge/'.$this->deskA->id.'?')));

        expect($this->notice->refresh()->acknowledged_at)->toBeNull();
    });

    it('acknowledges through the button’s signed twin as the account the link names', function (): void {
        $page = $this->get(messagingAckLinkFor($this->notice, $this->deskA->id));
        $storeUrl = 'http://admin.ack.test'.$page->viewData('page')['props']['acknowledgeUrl'];

        $this->post($storeUrl)->assertRedirect();

        expect($this->notice->refresh()->acknowledged_by_user_id)->toBe($this->deskA->id);
        expect(AuditLogEntry::query()->where('action', 'messaging.notice.acknowledged')->sole()->context['via'])->toBe('mail');
    });

    it('refuses an altered signature', function (string $alter): void {
        $url = messagingAckLinkFor($this->notice, $this->deskA->id);
        $altered = match ($alter) {
            'other user' => str_replace('/acknowledge/'.$this->deskA->id, '/acknowledge/'.$this->deskB->id, $url),
            'signature' => preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $url),
        };

        $this->get($altered)->assertForbidden();
        $this->post($altered)->assertForbidden();

        expect($this->notice->refresh()->acknowledged_at)->toBeNull();
    })->with(['other user', 'signature']);

    it('refuses an expired link', function (): void {
        $url = messagingAckLinkFor($this->notice, $this->deskA->id);

        $this->travelTo(now()->addDays(NoticeLinks::ACKNOWLEDGE_LINK_DAYS)->addMinute());

        $this->get($url)->assertForbidden();
    });

    it('refuses a link whose account can no longer see the subject', function (): void {
        $page = $this->get(messagingAckLinkFor($this->notice, $this->deskA->id));
        $storeUrl = 'http://admin.ack.test'.$page->viewData('page')['props']['acknowledgeUrl'];
        DB::table('model_has_roles')->where('model_id', $this->deskA->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->post($storeUrl)->assertForbidden();

        expect($this->notice->refresh()->acknowledged_at)->toBeNull();
    });
});
