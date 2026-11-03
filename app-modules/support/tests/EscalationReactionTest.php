<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Support\Actions\AssignSupportRequest;
use Konventix\Support\Actions\PostSupportMessage;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;

/*
 * A reaction stops the escalation's clock at once (D-ESC-05, design §5.4),
 * in the reacting Action's own transaction. Since #649 AP4 the clock is the
 * request's notice on Messaging's chain (`StopNoticeClocks`).
 */

function supportEscalationPending(array $attributes = []): SupportRequest
{
    $request = SupportRequest::factory()->create($attributes);
    supportEscalationNotice($request, stageReached: 1, clock: now()->addMinutes(30));

    return $request;
}

it('clears the clock when the request leaves received', function (): void {
    $request = supportEscalationPending();

    app(TransitionSupportRequest::class)->handle($request, SupportRequestState::Seen);

    expect(supportEscalationClock($request))->toBeNull();
});

it('clears the clock when the request is assigned', function (): void {
    $brand = $this->withBrand();
    $holder = supportHolder($brand->id, [Permission::TriageRequests->value], 'Desk');
    $request = supportEscalationPending(['filed_on_brand_id' => $brand->id]);

    app(AssignSupportRequest::class)->handle($request, $holder->id);

    expect(supportEscalationClock($request))->toBeNull();
});

it('clears the clock on a staff message, internal or external', function (MessageVisibility $visibility): void {
    $request = supportEscalationPending();

    app(PostSupportMessage::class)->handle($request, $visibility, 'On it.', (string) Str::ulid());

    expect(supportEscalationClock($request))->toBeNull();
})->with([MessageVisibility::Internal, MessageVisibility::External]);

it('keeps the clock when the reporter writes', function (): void {
    $reporterId = (string) Str::ulid();
    $account = supportEscalationPending(['user_id' => $reporterId, 'email' => null]);
    $guest = supportEscalationPending(['user_id' => null, 'email' => 'guest@example.test']);

    app(PostSupportMessage::class)->handle($account, MessageVisibility::External, 'Still broken.', $reporterId);
    app(PostSupportMessage::class)->handle($guest, MessageVisibility::External, 'Still broken.', null);

    expect(supportEscalationClock($account))->not->toBeNull()
        ->and(supportEscalationClock($guest))->not->toBeNull();
});

it('does not restart escalation when a resolved request is reopened (D-ESC-10)', function (): void {
    $request = supportEscalationPending();
    $transition = app(TransitionSupportRequest::class);

    $transition->handle($request, SupportRequestState::Seen);
    $transition->handle($request->refresh(), SupportRequestState::Resolved);
    $transition->handle($request->refresh(), SupportRequestState::InProgress);

    expect(supportEscalationClock($request))->toBeNull();
});

it('clears the clock even through a stale model', function (): void {
    $request = supportEscalationPending();
    $stale = SupportRequest::query()->findOrFail($request->getKey());

    app(TransitionSupportRequest::class)->handle($stale, SupportRequestState::Seen);

    expect(supportEscalationClock($request))->toBeNull();

    $brand = $this->withBrand();
    $holder = supportHolder($brand->id, [Permission::TriageRequests->value], 'Desk');
    $other = supportEscalationPending(['filed_on_brand_id' => $brand->id]);
    $staleOther = SupportRequest::query()->findOrFail($other->getKey());

    app(AssignSupportRequest::class)->handle($staleOther, $holder->id);

    expect(supportEscalationClock($other))->toBeNull();
});

it('stops only the clock of the request that reacted', function (): void {
    $request = supportEscalationPending();
    $untouched = supportEscalationPending();

    app(TransitionSupportRequest::class)->handle($request, SupportRequestState::Seen);

    expect(supportEscalationClock($request))->toBeNull()
        ->and(supportEscalationClock($untouched))->not->toBeNull();
});
