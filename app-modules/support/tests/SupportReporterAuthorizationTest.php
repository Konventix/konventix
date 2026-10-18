<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Support\Actions\OpenSupportRequest;
use Konventix\Support\Actions\PostReporterReply;
use Konventix\Support\Actions\ReissueSupportLink;
use Konventix\Support\Data\SupportContextData;
use Konventix\Support\Data\SupportRequestInputData;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Exceptions\SupportRequestClosed;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;
use Konventix\Support\Queries\GuestSupportRequestQuery;
use Konventix\Support\Queries\MySupportRequestsQuery;
use Konventix\Support\Queries\ReporterMessagesQuery;

/**
 * ADR-0015 for the reporter surfaces (addendum §4, R1, R4): one denial and
 * one allow test per Action, the guest paths as their named system actors,
 * and the three Queries. The pages themselves stay pinned by MyRequestsTest,
 * GuestAccessTest and SupportRequestSubmissionTest.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->brand = $this->withBrand();
    $this->reporter = User::factory()->create();
    $this->request = SupportRequest::factory()
        ->byUser($this->reporter->id)
        ->filedOnBrand($this->brand->id)
        ->create();
    $this->guestRequest = SupportRequest::factory()
        ->byGuest('visitor@example.test')
        ->filedOnBrand($this->brand->id)
        ->create();
});

function supportReporterInput(): SupportRequestInputData
{
    return SupportRequestInputData::validateAndCreate(supportSubmission());
}

it('refuses OpenSupportRequest for somebody else\'s account, audited', function (): void {
    $before = SupportRequest::query()->count();

    supportAssertDenied(
        OpenSupportRequest::class,
        input: supportReporterInput(),
        context: SupportContextData::ofNothing(),
        userId: (string) Str::ulid(),
        brandId: $this->brand->id,
    );

    expect(SupportRequest::query()->count())->toBe($before);
});

it('refuses PostReporterReply on somebody else\'s report, audited', function (): void {
    supportAssertDenied(PostReporterReply::class, $this->request, 'Not mine.', null);

    expect(SupportRequestMessage::query()->count())->toBe(0);
});

it('refuses ReissueSupportLink to a signed-in person, audited', function (): void {
    supportAssertDenied(ReissueSupportLink::class, $this->guestRequest->reference());

    expect(supportQueuedSends('support.request-link'))->toHaveCount(0);
});

it('lets a signed-in person open a report for themselves', function (): void {
    $this->actingAs($this->reporter);

    $opened = app(ActionDispatcher::class)->dispatch(
        OpenSupportRequest::class,
        input: supportReporterInput(),
        context: SupportContextData::ofNothing(),
        userId: $this->reporter->id,
        brandId: $this->brand->id,
    );

    expect($opened->user_id)->toBe($this->reporter->id)
        ->and($opened->email)->toBeNull()
        ->and($opened->filed_on_brand_id)->toBe($this->brand->id);
});

it('lets a guest open a report as support:guest-open', function (): void {
    $opened = app(ActionDispatcher::class)
        ->as(Actor::system('support:guest-open'))
        ->dispatch(
            OpenSupportRequest::class,
            input: supportReporterInput(),
            context: SupportContextData::ofNothing(),
            userId: null,
            brandId: $this->brand->id,
        );

    expect($opened->user_id)->toBeNull()
        ->and($opened->email)->toBe('visitor@example.test');
});

it('lets the reporter reply to their own report, and refuses a closed one', function (): void {
    $this->actingAs($this->reporter);
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(PostReporterReply::class, $this->request, 'Still broken.', $this->reporter->id);

    $message = SupportRequestMessage::query()->where('support_request_id', $this->request->id)->sole();

    expect($message->body)->toBe('Still broken.')
        ->and($message->visibility)->toBe(MessageVisibility::External)
        ->and($message->author_user_id)->toBe($this->reporter->id);

    $closed = SupportRequest::factory()->byUser($this->reporter->id)->inState(SupportRequestState::Resolved)->create();

    expect(fn () => $dispatcher->dispatch(PostReporterReply::class, $closed, 'Too late.', $this->reporter->id))
        ->toThrow(SupportRequestClosed::class);
});

it('lets the signed guest link reply as support:guest-reply', function (): void {
    app(ActionDispatcher::class)
        ->as(Actor::system('support:guest-reply'))
        ->dispatch(PostReporterReply::class, $this->guestRequest, 'From the link.', null);

    $message = SupportRequestMessage::query()->where('support_request_id', $this->guestRequest->id)->sole();

    expect($message->body)->toBe('From the link.')
        ->and($message->author_user_id)->toBeNull();
});

it('mails the stored address a fresh link as support:guest-link', function (): void {
    app(ActionDispatcher::class)
        ->as(Actor::system('support:guest-link'))
        ->dispatch(ReissueSupportLink::class, $this->guestRequest->reference());

    $sends = supportQueuedSends('support.request-link');

    expect($sends)->toHaveCount(1)
        ->and($sends->first()->message->recipientEmail)->toBe('visitor@example.test');
});

it('gives a person only their own requests through MySupportRequestsQuery', function (): void {
    $stranger = User::factory()->create();
    SupportRequest::factory()->byUser($stranger->id)->create();
    $this->actingAs($this->reporter);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MySupportRequestsQuery::class)->pluck('id')->all())->toBe([$this->request->id])
        // A foreign report, a guest report (no owner) and an unknown id are
        // all just absent, so the controller's firstOrFail() answers 404.
        ->and(fn () => $dispatcher->query(MySupportRequestsQuery::class)->whereKey($this->guestRequest->id)->firstOrFail())->toThrow(ModelNotFoundException::class)
        ->and($dispatcher->as(Actor::system('support:guest'))->query(MySupportRequestsQuery::class)->count())->toBe(0);
});

it('reads a signed-link request only as the guest system actor', function (): void {
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->as(Actor::system('support:guest'))->query(GuestSupportRequestQuery::class, $this->guestRequest->id)->firstOrFail()->id)->toBe($this->guestRequest->id)
        ->and(fn () => $dispatcher->as(Actor::system('support:guest'))->query(GuestSupportRequestQuery::class, (string) Str::ulid())->firstOrFail())->toThrow(ModelNotFoundException::class);

    $this->actingAs($this->reporter);

    expect($dispatcher->query(GuestSupportRequestQuery::class, $this->guestRequest->id)->count())->toBe(0);
});

it('shows the reporter the external entries of their own requests only', function (): void {
    SupportRequestMessage::factory()->create(['support_request_id' => $this->request->id, 'visibility' => MessageVisibility::External, 'body' => 'Visible.']);
    SupportRequestMessage::factory()->create(['support_request_id' => $this->request->id, 'visibility' => MessageVisibility::Internal, 'body' => 'Staff only.']);
    SupportRequestMessage::factory()->create(['support_request_id' => $this->guestRequest->id, 'visibility' => MessageVisibility::External, 'body' => 'Not yours.']);
    $ids = [$this->request->id, $this->guestRequest->id];
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($this->reporter);

    expect($dispatcher->query(ReporterMessagesQuery::class, $ids)->pluck('body')->all())->toBe(['Visible.']);

    // The guest page reads one request's thread as the system actor.
    expect($dispatcher->as(Actor::system('support:guest'))->query(ReporterMessagesQuery::class, [$this->guestRequest->id])->pluck('body')->all())->toBe(['Not yours.']);
});

it('refuses the account list to nobody signed in', function (): void {
    expect(fn () => app(ActionDispatcher::class)->query(MySupportRequestsQuery::class))
        ->toThrow(MissingActor::class);
});

it('answers somebody else\'s report and a guest report with 404 on the account routes', function (): void {
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get('/my/support-requests/'.$this->request->id)->assertNotFound();
    $this->actingAs($stranger)->post('/my/support-requests/'.$this->request->id.'/reply', ['body' => 'Hi'])->assertNotFound();
    $this->actingAs($this->reporter)->get('/my/support-requests/'.$this->guestRequest->id)->assertNotFound();

    expect(SupportRequestMessage::query()->count())->toBe(0);
});
