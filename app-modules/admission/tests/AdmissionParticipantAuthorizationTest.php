<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Actions\ClaimAdmission;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Actions\RevokeClaimLink;
use Konventix\Admission\Actions\SendClaimLink;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Queries\BoughtRegistrationAdmissionsQuery;
use Konventix\Admission\Queries\ClaimLinkQuery;
use Konventix\Admission\Queries\HeldAdmissionsQuery;
use Konventix\Admission\Queries\LiveClaimLinkQuery;
use Konventix\Admission\Queries\ManagedAdmissionQuery;
use Konventix\Admission\Queries\ManagedAdmissionsQuery;
use Konventix\Admission\Queries\OwnAdmissionQuery;
use Konventix\Admission\Queries\OwnHeldAdmissionQuery;
use Konventix\Admission\Support\BuildTicketManager;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;

/**
 * ADR-0015 step 2 for Admission's participant surface (addendum §3.2, §3.3,
 * §3.5, R4, R8): one denial and one allow per Action, a foreign row per
 * Query, the account entry and the ticket manager's buyer-scoped read. The
 * route behaviour (404 for a stranger, §5 #2) stays pinned by
 * HolderRoutesTest, TicketPageTest and TicketDownloadControllerTest. Helper
 * names prefixed `admissionParticipant`: Pest helpers are process-global.
 */
function admissionParticipantTicket(User $buyer, array $overrides = []): Admission
{
    return Admission::factory()->forRegistration((string) Str::ulid())->create(array_merge([
        'holder_user_id' => null,
        'state' => AdmissionState::Issued,
        'buyer_user_id' => $buyer->id,
    ], $overrides));
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->buyer = User::factory()->create();
    $this->stranger = User::factory()->create();
});

it('refuses AssignHolder to somebody acting in the buyer\'s name, audited and logged', function (): void {
    $admission = admissionParticipantTicket($this->buyer);

    admissionAssertDenied(AssignHolder::class, $admission, $this->buyer->id, AssignHolder::ACTOR_MANAGER, $this->buyer->id);

    expect($admission->fresh()->holder_user_id)->toBeNull();
});

it('refuses AssignHolder to a person naming themselves on a ticket they did not buy', function (): void {
    $admission = admissionParticipantTicket($this->buyer);
    Log::spy();
    $this->actingAs($this->stranger);

    expect(fn () => app(ActionDispatcher::class)->dispatch(AssignHolder::class, $admission, $this->stranger->id, AssignHolder::ACTOR_MANAGER, $this->stranger->id))
        ->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(AssignHolder::class);
    expect($admission->fresh()->holder_user_id)->toBeNull();
});

it('lets the buyer name themselves the holder through the dispatcher', function (): void {
    $admission = admissionParticipantTicket($this->buyer);
    $this->actingAs($this->buyer);

    app(ActionDispatcher::class)->dispatch(AssignHolder::class, $admission, $this->buyer->id, AssignHolder::ACTOR_MANAGER, $this->buyer->id);

    expect($admission->fresh()->holder_user_id)->toBe($this->buyer->id);
});

it('lets a desk account with admission.assign-holder name anybody through the dispatcher', function (): void {
    $admission = admissionParticipantTicket($this->buyer);
    $desk = admissionUserWithPermission($this->brand->id, 'admission.assign-holder');
    $someone = (string) Str::ulid();
    $this->actingAs($desk);

    app(ActionDispatcher::class)->dispatch(AssignHolder::class, $admission, $someone, AssignHolder::ACTOR_OPERATOR, $desk->id);

    expect($admission->fresh()->holder_user_id)->toBe($someone);
});

it('refuses UnassignHolder to somebody acting in the buyer\'s name, audited and logged', function (): void {
    $admission = admissionParticipantTicket($this->buyer, ['holder_user_id' => $this->buyer->id, 'state' => AdmissionState::Assigned]);

    admissionAssertDenied(UnassignHolder::class, $admission, UnassignHolder::ACTOR_MANAGER, $this->buyer->id, UnassignHolder::REASON_MANAGER);

    expect($admission->fresh()->holder_user_id)->toBe($this->buyer->id);
});

it('lets the buyer take a ticket back through the dispatcher', function (): void {
    $admission = admissionParticipantTicket($this->buyer, ['holder_user_id' => $this->stranger->id, 'state' => AdmissionState::Assigned]);
    $this->actingAs($this->buyer);

    app(ActionDispatcher::class)->dispatch(UnassignHolder::class, $admission, UnassignHolder::ACTOR_MANAGER, $this->buyer->id, UnassignHolder::REASON_MANAGER);

    expect($admission->fresh()->holder_user_id)->toBeNull();
});

it('lets a desk account with admission.reassign-holder take a ticket back through the dispatcher', function (): void {
    $admission = admissionParticipantTicket($this->buyer, ['holder_user_id' => $this->stranger->id, 'state' => AdmissionState::Assigned]);
    $desk = admissionUserWithPermission($this->brand->id, 'admission.reassign-holder');
    $this->actingAs($desk);

    app(ActionDispatcher::class)->dispatch(UnassignHolder::class, $admission, UnassignHolder::ACTOR_OPERATOR, $desk->id, UnassignHolder::REASON_DESK);

    expect($admission->fresh()->holder_user_id)->toBeNull();
});

it('refuses IssueAdmissionClaimLink to anybody but the buyer, audited and logged', function (): void {
    $admission = admissionParticipantTicket($this->buyer);

    admissionAssertDenied(IssueAdmissionClaimLink::class, $admission, 'friend@example.test');

    expect(AdmissionClaimLink::query()->where('admission_id', $admission->id)->count())->toBe(0);
});

it('lets the buyer issue a claim link through the dispatcher', function (): void {
    $admission = admissionParticipantTicket($this->buyer);
    $this->actingAs($this->buyer);

    $link = app(ActionDispatcher::class)->dispatch(IssueAdmissionClaimLink::class, $admission, 'friend@example.test');

    expect($link)->toBeInstanceOf(AdmissionClaimLink::class)
        ->and($link->intended_email)->toBe('friend@example.test');
});

it('refuses RevokeClaimLink to anybody but the buyer, audited and logged', function (): void {
    $link = app(IssueAdmissionClaimLink::class)->handle(admissionParticipantTicket($this->buyer), null);

    admissionAssertDenied(RevokeClaimLink::class, $link);

    expect($link->fresh()->revoked_at)->toBeNull();
});

it('lets the buyer withdraw their claim link through the dispatcher', function (): void {
    $link = app(IssueAdmissionClaimLink::class)->handle(admissionParticipantTicket($this->buyer), null);
    $this->actingAs($this->buyer);

    app(ActionDispatcher::class)->dispatch(RevokeClaimLink::class, $link);

    expect($link->fresh()->revoked_at)->not->toBeNull();
});

it('refuses SendClaimLink to anybody but the buyer, audited and logged', function (): void {
    Queue::fake();
    $admission = admissionParticipantTicket($this->buyer);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission, 'friend@example.test');

    admissionAssertDenied(SendClaimLink::class, $link, $admission, $this->buyer->id);

    Queue::assertNothingPushed();
});

it('lets the buyer mail their bound claim link through the dispatcher', function (): void {
    Queue::fake();
    $admission = admissionParticipantTicket($this->buyer);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission, 'friend@example.test');
    $this->actingAs($this->buyer);

    $sent = app(ActionDispatcher::class)->dispatch(SendClaimLink::class, $link, $admission, $this->buyer->id);

    expect($sent)->toBeTrue();
    Queue::assertPushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->recipientEmail === 'friend@example.test');
});

it('refuses ClaimAdmission in somebody else\'s name, audited and logged', function (): void {
    $link = app(IssueAdmissionClaimLink::class)->handle(admissionParticipantTicket($this->buyer), null);

    admissionAssertDenied(ClaimAdmission::class, $link->id, $this->stranger->id, $this->stranger->email);

    expect($link->fresh()->claimed_at)->toBeNull();
});

it('lets a signed-in person claim a link for themselves through the dispatcher', function (): void {
    $admission = admissionParticipantTicket($this->buyer);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission, null);
    $this->actingAs($this->stranger);

    app(ActionDispatcher::class)->dispatch(ClaimAdmission::class, $link->id, $this->stranger->id, $this->stranger->email);

    expect($admission->fresh()->holder_user_id)->toBe($this->stranger->id);
});

it('reads only the person\'s own held, live tickets through HeldAdmissionsQuery', function (): void {
    $mine = admissionParticipantTicket($this->stranger, ['holder_user_id' => $this->buyer->id, 'state' => AdmissionState::Assigned]);
    Admission::factory()->revoked()->create(['holder_user_id' => $this->buyer->id]);
    $foreign = admissionParticipantTicket($this->buyer, ['holder_user_id' => $this->stranger->id, 'state' => AdmissionState::Assigned]);
    $this->actingAs($this->buyer);
    $query = fn () => app(ActionDispatcher::class)->query(HeldAdmissionsQuery::class);

    expect($query()->pluck('id')->all())->toBe([$mine->id])
        ->and(fn () => $query()->whereKey($foreign->id)->firstOrFail())->toThrow(ModelNotFoundException::class);
});

it('reads only tickets the person bought for somebody else through ManagedAdmissionsQuery', function (): void {
    $managed = admissionParticipantTicket($this->buyer);
    admissionParticipantTicket($this->buyer, ['holder_user_id' => $this->buyer->id, 'state' => AdmissionState::Assigned]);
    $foreign = admissionParticipantTicket($this->stranger);
    $this->actingAs($this->buyer);
    $query = fn () => app(ActionDispatcher::class)->query(ManagedAdmissionsQuery::class);

    expect($query()->pluck('id')->all())->toBe([$managed->id])
        ->and(fn () => $query()->whereKey($foreign->id)->firstOrFail())->toThrow(ModelNotFoundException::class);
});

it('finds a ticket for its holder and its buyer through OwnAdmissionQuery, and nobody else', function (): void {
    $held = admissionParticipantTicket($this->stranger, ['holder_user_id' => $this->buyer->id, 'state' => AdmissionState::Assigned]);
    $bought = admissionParticipantTicket($this->buyer);
    $foreign = admissionParticipantTicket($this->stranger);
    $this->actingAs($this->buyer);
    $find = fn (Admission $admission) => app(ActionDispatcher::class)->query(OwnAdmissionQuery::class)->whereKey($admission->id)->firstOrFail();

    expect($find($held)->id)->toBe($held->id)
        ->and($find($bought)->id)->toBe($bought->id)
        ->and(fn () => $find($foreign))->toThrow(ModelNotFoundException::class);
});

it('finds a ticket only for its holder through OwnHeldAdmissionQuery', function (): void {
    $held = admissionParticipantTicket($this->stranger, ['holder_user_id' => $this->buyer->id, 'state' => AdmissionState::Assigned]);
    $boughtNotHeld = admissionParticipantTicket($this->buyer);
    $this->actingAs($this->buyer);
    $find = fn (Admission $admission) => app(ActionDispatcher::class)->query(OwnHeldAdmissionQuery::class)->whereKey($admission->id)->firstOrFail();

    expect($find($held)->id)->toBe($held->id)
        ->and(fn () => $find($boughtNotHeld))->toThrow(ModelNotFoundException::class);
});

it('reads a registration\'s live admissions only for their buyer through BoughtRegistrationAdmissionsQuery', function (): void {
    $registrationId = (string) Str::ulid();
    $live = Admission::factory()->forRegistration($registrationId)->create(['buyer_user_id' => $this->buyer->id]);
    Admission::factory()->forRegistration($registrationId)->revoked()->create(['buyer_user_id' => $this->buyer->id]);

    $this->actingAs($this->buyer);
    expect(app(ActionDispatcher::class)->query(BoughtRegistrationAdmissionsQuery::class, $registrationId)->pluck('id')->all())->toBe([$live->id]);

    $this->actingAs($this->stranger);
    expect(fn () => app(ActionDispatcher::class)->query(BoughtRegistrationAdmissionsQuery::class, $registrationId)->firstOrFail())
        ->toThrow(ModelNotFoundException::class);
});

it('finds a ticket only for its buyer through ManagedAdmissionQuery', function (): void {
    $admission = admissionParticipantTicket($this->buyer, ['holder_user_id' => $this->stranger->id, 'state' => AdmissionState::Assigned]);
    $find = fn () => app(ActionDispatcher::class)->query(ManagedAdmissionQuery::class)->whereKey($admission->id)->firstOrFail();

    $this->actingAs($this->buyer);
    expect($find()->id)->toBe($admission->id);

    $this->actingAs($this->stranger);
    expect($find)->toThrow(ModelNotFoundException::class);
});

it('finds the live claim link of a ticket only for its buyer through LiveClaimLinkQuery', function (): void {
    $admission = admissionParticipantTicket($this->buyer);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission, null);
    $find = fn () => app(ActionDispatcher::class)->query(LiveClaimLinkQuery::class, $admission->id)->firstOrFail();

    $this->actingAs($this->buyer);
    expect($find()->id)->toBe($link->id);

    $this->actingAs($this->stranger);
    expect($find)->toThrow(ModelNotFoundException::class);
});

it('lets any signed-in person open a claim link they were sent through ClaimLinkQuery', function (): void {
    $link = app(IssueAdmissionClaimLink::class)->handle(admissionParticipantTicket($this->buyer), null);
    $this->actingAs($this->stranger);

    expect(ClaimLinkQuery::capability())->toBe(Capability::Authenticated)
        ->and(app(ActionDispatcher::class)->query(ClaimLinkQuery::class)->whereKey($link->id)->firstOrFail()->id)->toBe($link->id);
});

it('shows "My tickets" in the account menu through HeldAdmissionsQuery, and not without a signed-in person', function (): void {
    $this->actingAs($this->buyer);

    $entry = app(NavigationRegistry::class)->visible(NavigationItem::AREA_ACCOUNT)
        ->first(fn (NavigationItem $item): bool => $item->url === '/my/tickets');

    expect($entry)->not->toBeNull()
        ->and($entry->query)->toBe(HeldAdmissionsQuery::class);

    auth()->logout();

    expect(app(NavigationRegistry::class)->visible(NavigationItem::AREA_ACCOUNT)
        ->contains(fn (NavigationItem $item): bool => $item->url === '/my/tickets'))->toBeFalse();
});

it('builds the ticket manager only from admissions the viewer bought', function (): void {
    $registrationId = (string) Str::ulid();
    Admission::factory()->forRegistration($registrationId)->create(['buyer_user_id' => $this->buyer->id]);

    $this->actingAs($this->stranger);
    expect(app(BuildTicketManager::class)->handle($registrationId, $this->stranger->id))->toBeNull();

    $this->actingAs($this->buyer);
    expect(app(BuildTicketManager::class)->handle($registrationId, $this->buyer->id)?->ticketCount)->toBe(1);
});

it('hands the ticket manager an invitation\'s expiry as an ISO 8601 instant for the browser to word', function (): void {
    // ADR-0088: not a server string in the brand's zone — the manager reads
    // it in their own zone and language, like every other timestamp.
    $registrationId = (string) Str::ulid();
    $admission = Admission::factory()->forRegistration($registrationId)->create([
        'buyer_user_id' => $this->buyer->id,
        'holder_user_id' => null,
        'state' => AdmissionState::Issued,
    ]);
    $this->actingAs($this->buyer);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission, 'friend@example.test');

    $manager = app(BuildTicketManager::class)->handle($registrationId, $this->buyer->id);

    expect($manager?->admissions[0]->invite?->expiresAt)->toBe($link->expires_at->toIso8601String());
});
