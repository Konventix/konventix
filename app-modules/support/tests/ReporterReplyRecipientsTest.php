<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Support\Actions\PostReporterReply;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Lookups\SupportNoticeRecipients;
use Konventix\Support\Models\SupportRequest;

/*
 * D-ESC-06: who hears about a reporter's reply. The reached stages are the
 * request's notice on Messaging's chain since #649 AP4.
 */

beforeEach(function (): void {
    $this->operator = supportOperator('admin.reply-recipients.test');
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->a = supportEscalationDesk($this->brand->id, 'Desk A');
    $this->b = supportEscalationDesk($this->brand->id, 'Desk B');
    $this->c = supportEscalationDesk($this->brand->id, 'Desk C');
    $this->request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
});

it('goes to the assignee alone when one is set', function (): void {
    supportEscalationRow($this->request, 1, [$this->a->id]);
    $this->request->forceFill(['assigned_to_user_id' => $this->b->id])->save();

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([$this->b->id]);
});

it('goes to exactly the union of the stages notified so far', function (): void {
    supportEscalationRow($this->request, 1, [$this->a->id]);
    supportEscalationRow($this->request, 2, [$this->b->id], skipped: [(string) Str::ulid()]);

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toEqualCanonicalizing([$this->a->id, $this->b->id]);
});

it('never reaches a stage that has not been reached', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$this->b->id]);
    supportEscalationStage($this->operator->getKey(), 3, [$this->c->id]);
    supportEscalationRow($this->request, 1, [$this->a->id]);

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([$this->a->id]);
});

it('falls back to stage one for a request that predates escalation (no notice)', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id, (string) Str::ulid()]);
    supportEscalationStage($this->operator->getKey(), 2, [$this->b->id]);

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([$this->a->id]);
});

it('falls back to stage one resolved through its group and role', function (): void {
    $grouped = supportEscalationDesk($this->brand->id, 'Grouped');
    $holder = supportRoleMember($this->brand->id, 'Technik');
    $triageOnly = supportRoleMember($this->brand->id, 'Triage only', ['support.triage-requests']);
    $group = supportEscalationGroup($this->operator->getKey(), 'G', [$grouped->id, $triageOnly->id]);
    supportEscalationStage($this->operator->getKey(), 1, [], groupIds: [$group->id], roleKeys: ['name:Technik']);

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toEqualCanonicalizing([$grouped->id, $holder->id]);
});

it('is empty when stage one reached nobody and nothing else did', function (): void {
    supportEscalationRow($this->request, 1, [], skipped: [(string) Str::ulid()]);

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([]);
});

it('mails a reporter reply to the notified people only', function (): void {
    supportEscalationRow($this->request, 1, [$this->a->id]);
    $request = SupportRequest::factory()->byGuest('visitor@example.test')->filedOnBrand($this->brand->id)
        ->inState(SupportRequestState::InProgress)->create(['contact_consent' => true]);
    supportEscalationRow($request, 1, [$this->a->id]);
    Queue::fake();

    app(PostReporterReply::class)->handle($request, 'Still broken.', null);

    expect(supportQueuedSends('support.request-notice')->pluck('message.recipientId')->unique()->values()->all())->toBe([$this->a->id]);
});

it('falls back to the notified people when the assignee can no longer see the request', function (): void {
    supportEscalationRow($this->request, 1, [$this->a->id]);
    $outsider = User::factory()->create();
    $this->request->forceFill(['assigned_to_user_id' => $outsider->id])->save();

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([$this->a->id]);
});

it('leaves out a notified person who lost access to the brand', function (): void {
    $lost = User::factory()->create();
    supportEscalationRow($this->request, 1, [$this->a->id, $lost->id]);

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([$this->a->id]);
});

it('pages nobody early while a delayed stage one is pending', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id], delay: 15, pause: false);
    supportEscalationNotice($this->request, stageReached: 0, clock: now()->addMinutes(15));

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([]);
});

it('mails no reply and logs no warning while stage one is pending', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id], delay: 15, pause: false);
    $request = SupportRequest::factory()->byGuest('visitor@example.test')->filedOnBrand($this->brand->id)
        ->create(['contact_consent' => true]);
    supportEscalationNotice($request, stageReached: 0, clock: now()->addMinutes(15));
    Queue::fake();
    Log::spy();

    app(PostReporterReply::class)->handle($request, 'Still broken.', null);

    expect(supportQueuedSends('support.request-notice'))->toHaveCount(0);
    Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'A support reply reached nobody'));
});

it('falls back to stage one after a reaction stopped the chain before it', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id], delay: 15, pause: false);
    supportEscalationNotice($this->request, stageReached: 0, clock: null);
    $this->request->forceFill(['seen_at' => now()])->save();

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([$this->a->id]);
});

it('falls back to the default chain\'s stage one (D-ESC-08) when nothing is configured', function (): void {
    $admin = supportConsoleUser($this->operator, roleName: 'Reply Admin');

    expect(app(SupportNoticeRecipients::class)->for($this->request))->toBe([$admin->id]);
});

it('takes a console filing\'s viewers from the operator its notice was raised for (#483)', function (): void {
    $other = supportOperator('admin.reply-recipients-other.test');
    Brand::factory()->for($other)->create();
    $otherAdmin = supportConsoleUser($other, roleName: 'Other Admin');
    $console = SupportRequest::factory()->create();
    // The notice knows its operator; no request context is resolved here, so
    // the oldest-brand fallback would have answered another operator.
    $notice = supportEscalationNotice($console, stageReached: 1);
    $notice->forceFill(['operator_id' => $other->getKey()])->save();
    supportEscalationRow($console, 1, [$otherAdmin->id]);

    expect(app(SupportNoticeRecipients::class)->for($console))->toBe([$otherAdmin->id]);
});
