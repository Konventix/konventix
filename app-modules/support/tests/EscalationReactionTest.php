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

function supportEscalationPending(array $attributes = []): SupportRequest
{
    return SupportRequest::factory()->create([...$attributes, 'escalation_stage' => 1, 'next_escalation_at' => now()->addMinutes(30)]);
}

it('clears the clock when the request leaves received', function (): void {
    $request = supportEscalationPending();

    app(TransitionSupportRequest::class)->handle($request, SupportRequestState::Seen);

    expect($request->refresh()->next_escalation_at)->toBeNull();
});

it('clears the clock when the request is assigned', function (): void {
    $brand = $this->withBrand();
    $holder = supportHolder($brand->id, [Permission::TriageRequests->value], 'Desk');
    $request = supportEscalationPending(['filed_on_brand_id' => $brand->id]);

    app(AssignSupportRequest::class)->handle($request, $holder->id);

    expect($request->refresh()->next_escalation_at)->toBeNull();
});

it('clears the clock on a staff message, internal or external', function (MessageVisibility $visibility): void {
    $request = supportEscalationPending();

    app(PostSupportMessage::class)->handle($request, $visibility, 'On it.', (string) Str::ulid());

    expect($request->refresh()->next_escalation_at)->toBeNull();
})->with([MessageVisibility::Internal, MessageVisibility::External]);

it('keeps the clock when the reporter writes', function (): void {
    $reporterId = (string) Str::ulid();
    $account = supportEscalationPending(['user_id' => $reporterId, 'email' => null]);
    $guest = supportEscalationPending(['user_id' => null, 'email' => 'guest@example.test']);

    app(PostSupportMessage::class)->handle($account, MessageVisibility::External, 'Still broken.', $reporterId);
    app(PostSupportMessage::class)->handle($guest, MessageVisibility::External, 'Still broken.', null);

    expect($account->refresh()->next_escalation_at)->not->toBeNull()
        ->and($guest->refresh()->next_escalation_at)->not->toBeNull();
});

it('does not restart escalation when a resolved request is reopened (D-ESC-10)', function (): void {
    $request = supportEscalationPending();
    $transition = app(TransitionSupportRequest::class);

    $transition->handle($request, SupportRequestState::Seen);
    $transition->handle($request->refresh(), SupportRequestState::Resolved);
    $transition->handle($request->refresh(), SupportRequestState::InProgress);

    expect($request->refresh()->next_escalation_at)->toBeNull();
});

it('clears the clock even through a stale model that still shows it as cleared', function (): void {
    $request = supportEscalationPending();
    $stale = SupportRequest::query()->findOrFail($request->getKey());
    $stale->next_escalation_at = null;
    $stale->syncOriginalAttribute('next_escalation_at');

    app(TransitionSupportRequest::class)->handle($stale, SupportRequestState::Seen);

    expect($request->refresh()->next_escalation_at)->toBeNull();

    $brand = $this->withBrand();
    $holder = supportHolder($brand->id, [Permission::TriageRequests->value], 'Desk');
    $other = supportEscalationPending(['filed_on_brand_id' => $brand->id]);
    $staleOther = SupportRequest::query()->findOrFail($other->getKey());
    $staleOther->next_escalation_at = null;
    $staleOther->syncOriginalAttribute('next_escalation_at');

    app(AssignSupportRequest::class)->handle($staleOther, $holder->id);

    expect($other->refresh()->next_escalation_at)->toBeNull();
});
