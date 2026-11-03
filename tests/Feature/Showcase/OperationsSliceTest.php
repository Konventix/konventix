<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Operations\OperationsCompliance;
use Database\Seeders\Demo\Showcase\Operations\OperationsIdentity;
use Database\Seeders\Demo\Showcase\Operations\OperationsMessaging;
use Database\Seeders\Demo\Showcase\Operations\OperationsStaff;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcasePeopleSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseOperationsSlice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Konventix\Compliance\Database\Seeders\OperatorLegalTextsSeeder;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\ModuleResponseState;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Event\Models\Event;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;

/*
 * The operations slice (#639): messaging, support, compliance and identity on
 * the showcase brand (STORY.md "Brand-wide"). One showcase seed for the file
 * (`seedShowcaseOncePerFileForTest()`); the operator-wide rows a real instance
 * holds (legal texts, a retention rule, an escalation stage and group) are put
 * in place before it and compared after it.
 *
 * The other five slices are stubbed, so the file pins Operations alone:
 * what depends on their rows (a registration behind a support request, a
 * seat behind a notice) is asserted in ShowcaseIntegrationTest, which runs
 * the complete seed.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    Storage::fake((string) config('filesystems.exports_disk', 'exports'));
    stubShowcaseSlicesForTest(array_values(array_diff(ShowcaseSeeder::SLICES, [ShowcaseOperationsSlice::class])));

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        $operator = Operator::query()->orderBy('created_at')->firstOrFail();

        app(OperatorLegalTextsSeeder::class)->run();
        ChainStage::query()->create(['operator_id' => $operator->getKey(), 'notice_type' => 'support.request-opened', 'position' => 1, 'delay_minutes' => 0, 'pause_at_night' => false]);
        NoticeGroup::query()->create(['operator_id' => $operator->getKey(), 'name' => 'Bereitschaft']);

        operationsOperatorWideSnapshotForTest(operationsOperatorWideRowsForTest());
    });
});

/**
 * Every operator-wide row the slice must not touch, as JSON per table:
 * escalation stages and groups, the operator's mail and sign-in settings,
 * the token API, and the policies, versions and retention rules without a
 * brand.
 *
 * @return array<string, list<string>>
 */
function operationsOperatorWideRowsForTest(): array
{
    $rows = [];

    foreach ([
        'support_escalation_stages', 'support_escalation_stage_members', 'support_escalation_groups', 'support_escalation_group_members',
        'support_escalation_stage_groups', 'support_escalation_stage_roles', 'messaging_chain_stages', 'messaging_chain_stage_members',
        'messaging_notice_groups', 'messaging_notice_group_members', 'messaging_chain_stage_groups', 'messaging_chain_stage_roles',
        'messaging_operator_mail_settings', 'social_provider_settings',
        'console_oidc_settings', 'console_oidc_role_mappings', 'api_tokens', 'operators',
    ] as $table) {
        if (Schema::hasTable($table)) {
            $rows[$table] = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
        }
    }

    foreach (['policies', 'policy_versions', 'policy_bindings', 'retention_rules'] as $table) {
        $rows["{$table}:operator-wide"] = DB::table($table)->whereNull('brand_id')->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
    }

    return $rows;
}

/**
 * @param  array<string, list<string>>|null  $set
 * @return array<string, list<string>>
 */
function operationsOperatorWideSnapshotForTest(?array $set = null): array
{
    static $snapshot = [];

    if ($set !== null) {
        $snapshot = $set;
    }

    return $snapshot;
}

/**
 * @template TReturn
 *
 * @param  Closure(): TReturn  $callback
 * @return TReturn
 */
function operationsInBrandForTest(Closure $callback): mixed
{
    return app(BrandContext::class)->withBrand(showcaseBrandForTest(), $callback);
}

function operationsPersonaForTest(Persona $persona): User
{
    return User::query()->where('email', $persona->email())->sole();
}

function operationsMemberForTest(int $number): User
{
    return User::query()->where('email', ShowcasePeopleSeeder::memberEmail($number))->sole();
}

/**
 * Row counts of every table, the way the foundation's own re-run test takes
 * them: a second run must leave all of them as they are, the slice's tables
 * and everyone else's.
 *
 * @return array<string, int>
 */
function operationsRowCountsForTest(): array
{
    $skipped = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];
    $counts = [];

    foreach (Schema::getTables() as $table) {
        $name = (string) $table['name'];

        if (($table['schema'] ?? 'public') !== 'public' || in_array($name, $skipped, true) || str_starts_with($name, 'pulse_')) {
            continue;
        }

        $counts[$name] = DB::table($name)->count();
    }

    return $counts;
}

it('keeps the brand on the application mailer with a sender identity of its own and three German overrides', function () {
    $brand = showcaseBrandForTest();
    $settings = BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->sole();

    expect($settings->from_name)->toBe('Konventix Demo')
        ->and($settings->from_address)->toBe('noreply@demo.localhost')
        ->and($settings->reply_to)->toBe('hallo@demo.localhost')
        ->and($settings->timezone)->toBe('Europe/Berlin')
        // The application's own mailer: no transport, therefore no bounce mailbox of its own.
        ->and($settings->transport)->toBeNull()
        ->and($settings->bounce)->toBeNull();

    $overrides = TemplateOverride::withoutBrandScope()->where('brand_id', $brand->getKey())->orderBy('template_key')->get();

    expect($overrides->pluck('template_key')->all())->toBe(['messaging.announcement', 'registration.confirmed', 'support.request-received'])
        ->and($overrides->pluck('locale')->unique()->all())->toBe(['de'])
        ->and($overrides->every(fn (TemplateOverride $override): bool => filled($override->subject) && filled($override->body)))->toBeTrue();
});

it('lists suppressions that block, one that was lifted and the address that bounced for good', function () {
    $suppressions = Suppression::withoutBrandScope()->where('brand_id', showcaseBrandForTest()->getKey())->get()->keyBy('email');
    $bounced = operationsMemberForTest(OperationsMessaging::HARD_BOUNCE_MEMBER);

    expect($suppressions->keys()->sort()->values()->all())->toBe(collect([
        OperationsMessaging::SUPPRESSED_HARD, OperationsMessaging::SUPPRESSED_SOFT, OperationsMessaging::SUPPRESSED_COMPLAINT,
        OperationsMessaging::SUPPRESSED_LIFTED, $bounced->email,
    ])->sort()->values()->all())
        ->and($suppressions[OperationsMessaging::SUPPRESSED_HARD]->reason_code)->toBe('hard_bounce')
        ->and($suppressions[OperationsMessaging::SUPPRESSED_SOFT]->reason_code)->toBe('soft_bounce_repeated')
        ->and($suppressions[OperationsMessaging::SUPPRESSED_COMPLAINT]->reason_code)->toBe('complaint')
        ->and($suppressions[OperationsMessaging::SUPPRESSED_LIFTED]->lifted_at)->not->toBeNull()
        ->and($suppressions[OperationsMessaging::SUPPRESSED_HARD]->lifted_at)->toBeNull()
        ->and($suppressions[$bounced->email]->reason_code)->toBe('hard_bounce')
        ->and($suppressions[$bounced->email]->lifted_at)->toBeNull();

    $david = operationsPersonaForTest(Persona::David);
    $optOut = NotificationPreference::query()->where('recipient_id', $david->getKey())->where('topic_key', 'content.announcements')->sole();

    expect($optOut->channel)->toBe(Channel::Mail)
        ->and($optOut->enabled)->toBeFalse();
});

it('writes a delivery log that carries every status', function () {
    $rows = MessageRecord::withoutBrandScope()
        ->where('brand_id', showcaseBrandForTest()->getKey())
        ->where('correlation_key', OperationsMessaging::LOG_MARKER)
        ->get();

    expect($rows->pluck('status')->map(fn (MessageStatus $status): string => $status->value)->unique()->sort()->values()->all())
        ->toBe(collect(MessageStatus::cases())->map(fn (MessageStatus $status): string => $status->value)->sort()->values()->all());

    $byStatus = $rows->groupBy(fn (MessageRecord $row): string => $row->status->value);

    // The reasons the log screen prints next to a refusal or a failure.
    expect($byStatus['suppressed']->pluck('status_reason')->sort()->values()->all())->toBe(['preferences', 'suppression_list'])
        ->and($byStatus['skipped']->sole()->status_reason)->toBe('undeliverable_address')
        ->and($byStatus['withheld']->sole()->status_reason)->toBe('mail_allowlist')
        ->and($byStatus['failed']->sole()->attempts)->toBe(3)
        ->and($byStatus['failed']->sole()->last_error)->not->toBeEmpty()
        ->and($byStatus['failed']->sole()->failed_at)->not->toBeNull()
        ->and($byStatus['held']->pluck('hold_reason')->sort()->values()->all())->toBe([null, 'mail_quota'])
        ->and($byStatus['held']->every(fn (MessageRecord $row): bool => $row->hold_until->isFuture()))->toBeTrue()
        ->and($byStatus['bounced']->pluck('status_reason')->sort()->values()->all())->toBe(['hard_bounce', 'soft_bounce'])
        // Every row keeps the payload its template renders from, so a resend works.
        ->and($rows->every(fn (MessageRecord $row): bool => $row->payload !== [] && $row->channel === Channel::Mail))->toBeTrue()
        // The log is history: nothing a retention rule of a year would prune.
        ->and($rows->every(fn (MessageRecord $row): bool => $row->created_at->isAfter(now()->subYear())))->toBeTrue();

    // The after-show mail of the concluded edition went out two days after its last day,
    // as an instant (the event's zone is Berlin, the log's is the application's).
    $concluded = Event::withoutBrandScope()->where('slug', ShowcaseStage::Concluded->slug(CarbonImmutable::now()))->sole();

    expect($rows->contains(fn (MessageRecord $row): bool => $row->queued_at->equalTo(CarbonImmutable::instance($concluded->endsAtInstant())->addDays(2))))->toBeTrue();
});

it('records a hard and a soft bounce the way the collector does and marks the bounced member undeliverable', function () {
    $brand = showcaseBrandForTest();
    $bounces = MailBounce::withoutBrandScope()->where('brand_id', $brand->getKey())->orderBy('kind')->get();
    $member = operationsMemberForTest(OperationsMessaging::HARD_BOUNCE_MEMBER);

    expect($bounces->pluck('kind')->all())->toBe(['hard', 'soft'])
        ->and($bounces[0]->address)->toBe($member->email)
        ->and($bounces[0]->suppression_id)->not->toBeNull()
        // A single soft bounce suppresses nobody (three within a week do).
        ->and($bounces[1]->suppression_id)->toBeNull()
        ->and($member->isEmailUndeliverable())->toBeTrue()
        ->and($member->email_undeliverable_reason)->toBe('hard_bounce')
        ->and($member->email_verified_at)->toBeNull()
        ->and($member->state)->toBe(AccountState::Active);
});

it('puts read, unread and archived notices into the personas bells, each with its in-app log row', function () {
    $brand = showcaseBrandForTest();
    $notices = InboxNotification::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    $anna = User::query()->where('email', Persona::Anna->email())->sole();

    $forAnna = $notices->where('recipient_id', $anna->getKey());

    expect($forAnna->filter(fn (InboxNotification $notice): bool => $notice->isUnread())->count())->toBeGreaterThanOrEqual(2)
        ->and($forAnna->filter(fn (InboxNotification $notice): bool => ! $notice->isUnread() && ! $notice->isArchived())->count())->toBeGreaterThanOrEqual(1)
        ->and($forAnna->filter(fn (InboxNotification $notice): bool => $notice->isArchived())->count())->toBe(1)
        // Archiving implies read.
        ->and($notices->filter(fn (InboxNotification $notice): bool => $notice->isArchived() && $notice->read_at === null)->count())->toBe(0);

    foreach (Persona::cases() as $persona) {
        $user = User::query()->where('email', $persona->email())->sole();

        expect($notices->where('recipient_id', $user->getKey())->count())->toBeGreaterThanOrEqual(1, $persona->value);
    }

    $messageIds = MessageRecord::withoutBrandScope()
        ->where('brand_id', $brand->getKey())
        ->where('channel', Channel::InApp)
        ->where('status', MessageStatus::Sent)
        ->pluck('id');

    expect($notices->filter(fn (InboxNotification $notice): bool => $messageIds->contains($notice->message_id))->count())
        ->toBeGreaterThanOrEqual(12);
});

it('files requests on the demo brand in every state and every category, from members and guests', function () {
    $brand = showcaseBrandForTest();
    $requests = SupportRequest::query()->get();

    expect($requests->count())->toBeGreaterThanOrEqual(12)
        // Filed on the demo brand, none on the console and none on another brand.
        ->and($requests->pluck('filed_on_brand_id')->unique()->all())->toBe([$brand->getKey()])
        // Every state but `received` (none is left unseen, KonventixSupportUnseen).
        ->and($requests->pluck('state')->map(fn (SupportRequestState $state): string => $state->value)->unique()->sort()->values()->all())
        ->toBe(collect(SupportRequestState::values())->reject(fn (string $state): bool => $state === SupportRequestState::Received->value)->sort()->values()->all())
        ->and($requests->flatMap(fn (SupportRequest $request): array => $request->categories)->unique()->sort()->values()->all())
        ->toBe(collect(SupportCategory::values())->sort()->values()->all());

    $accounts = $requests->whereNotNull('user_id');
    $guests = $requests->whereNull('user_id');

    // Members are showcase accounts; guests leave an address only when they agree to be contacted.
    expect($accounts->count())->toBeGreaterThan(0)
        ->and($guests->count())->toBeGreaterThanOrEqual(3)
        ->and(User::query()->whereIn('id', $accounts->pluck('user_id'))->where('email', 'not like', '%@'.Persona::EMAIL_DOMAIN)->count())->toBe(0)
        ->and($guests->whereNotNull('email')->every(fn (SupportRequest $request): bool => $request->contact_consent && str_ends_with((string) $request->email, '@'.Persona::EMAIL_DOMAIN)))->toBeTrue()
        ->and($guests->whereNull('email')->count())->toBeGreaterThanOrEqual(1);

    // Closed requests are young: the purge takes them 180 days after closing.
    $closed = $requests->filter(fn (SupportRequest $request): bool => $request->state->isTerminal());

    expect($closed->count())->toBeGreaterThanOrEqual(4)
        ->and($closed->every(fn (SupportRequest $request): bool => $request->closed_at !== null && $request->closed_at->isAfter(now()->subDays(30))))->toBeTrue()
        ->and($requests->reject(fn (SupportRequest $request): bool => $request->state->isTerminal())->every(fn (SupportRequest $request): bool => $request->closed_at === null))->toBeTrue();
});

it('ties the requests to the events they are about and to the people who filed them', function () {
    $live = Event::withoutBrandScope()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole();
    $presale = Event::withoutBrandScope()->where('slug', ShowcaseStage::Presale->slug(CarbonImmutable::now()))->sole();
    $anna = User::query()->where('email', Persona::Anna->email())->sole();
    $emil = User::query()->where('email', Persona::Emil->email())->sole();
    $requests = SupportRequest::query()->get();

    $checkIn = $requests->first(fn (SupportRequest $request): bool => $request->user_id === $anna->getKey());
    $purchase = $requests->first(fn (SupportRequest $request): bool => $request->user_id === $emil->getKey());

    // Anna filed the check-in trouble at Live and was told it is solved.
    expect($checkIn->context->event)->toBe($live->slug)
        ->and($checkIn->context->brand)->toBe('demo')
        ->and($checkIn->categoryCases())->toBe([SupportCategory::Function])
        ->and($checkIn->state)->toBe(SupportRequestState::Resolved)
        ->and($checkIn->contact_consent)->toBeTrue()
        // Emil's purchase trouble belongs to the sale, and nobody has closed it.
        ->and($purchase->context->event)->toBe($presale->slug)
        ->and($purchase->categoryCases())->toBe([SupportCategory::PurchaseAffected])
        ->and($purchase->state)->toBe(SupportRequestState::InProgress)
        ->and($purchase->external_reference)->not->toBeNull();

    // A seat problem and the result-report trouble at Live, and the context a developer needs.
    $atLive = $requests->filter(fn (SupportRequest $request): bool => $request->context->event === $live->slug);

    expect($atLive->count())->toBeGreaterThanOrEqual(5)
        ->and($atLive->contains(fn (SupportRequest $request): bool => in_array(SupportCategory::Visibility->value, $request->categories, true)))->toBeTrue()
        ->and($requests->every(fn (SupportRequest $request): bool => $request->context->pageCorrelationId !== null && $request->context->release !== null && $request->context->viewport !== null))->toBeTrue();
});

it('answers requests with internal notes and external replies, assigns them and keeps one known issue', function () {
    $desk = operationsMemberForTest(OperationsStaff::MEMBER_NUMBER);
    $brand = showcaseBrandForTest();
    $requests = SupportRequest::query()->get();
    $messages = SupportRequestMessage::query()->get();

    expect($messages->where('visibility', MessageVisibility::Internal)->count())->toBeGreaterThanOrEqual(5)
        ->and($messages->where('visibility', MessageVisibility::External)->count())->toBeGreaterThanOrEqual(6)
        // The desk writes as an account; a reporter's own answer carries the reporter's id.
        ->and($messages->whereNotNull('author_user_id')->pluck('author_user_id')->unique()->count())->toBeGreaterThanOrEqual(2)
        ->and($messages->contains(fn (SupportRequestMessage $message): bool => $message->visibility === MessageVisibility::External
            && $message->author_user_id !== null
            && $requests->firstWhere('id', $message->support_request_id)?->user_id === $message->author_user_id))->toBeTrue()
        ->and($requests->whereNotNull('assigned_to_user_id')->pluck('assigned_to_user_id')->unique()->all())->toBe([$desk->getKey()])
        ->and($requests->whereNotNull('assigned_to_user_id')->count())->toBeGreaterThanOrEqual(5);

    // The desk is a Support Desk member of the brand, which is what lets a request be assigned to it.
    $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', OperationsStaff::ROLE_KEY)->sole();

    expect($role->users()->pluck('users.id')->all())->toBe([$desk->getKey()]);

    $known = $requests->where('is_known_issue', true);

    expect($known)->toHaveCount(1)
        ->and($known->sole()->known_issue_notice)->not->toBeEmpty()
        ->and($known->sole()->state->isTerminal())->toBeFalse()
        ->and($known->sole()->external_reference)->not->toBeNull();
});

it('reopens a request the reporter says was not solved, and leaves no request unopened', function () {
    $requests = SupportRequest::query()->get();

    // Resolved and reopened: seen once, no closure date any more.
    $reopened = $requests->first(fn (SupportRequest $request): bool => $request->resolved_at === null
        && $request->state === SupportRequestState::InProgress
        && $request->messages()->where('body', 'like', 'Wiedereröffnet:%')->exists());

    expect($reopened)->not->toBeNull()
        ->and($reopened->closed_at)->toBeNull()
        ->and($reopened->seen_at)->not->toBeNull()
        // KonventixSupportUnseen would fire on staging for a request left unopened.
        ->and($requests->where('state', SupportRequestState::Received))->toHaveCount(0)
        ->and($requests->every(fn (SupportRequest $request): bool => $request->seen_at !== null))->toBeTrue();
});

it('publishes the brand policies with a superseded, a current and a draft version of the terms', function () {
    $brand = showcaseBrandForTest();

    operationsInBrandForTest(function () use ($brand): void {
        $policies = Policy::query()->get()->keyBy('slug');

        expect($policies->keys()->sort()->values()->all())->toBe(['house-rules', 'photo-consent', 'privacy', 'terms'])
            ->and($policies->pluck('brand_id')->unique()->all())->toBe([$brand->getKey()]);

        $versions = PolicyVersion::query()->where('policy_id', $policies['terms']->getKey())->orderBy('version')->get()->keyBy('version');

        expect($versions['v1.0']->state)->toBe(PolicyVersionState::Superseded)
            ->and($versions['v2.0']->state)->toBe(PolicyVersionState::Published)
            ->and($versions['v2.0']->requires_consent)->toBeTrue()
            ->and($versions['v3.0']->state)->toBe(PolicyVersionState::Draft)
            ->and($versions['v3.0']->published_at)->toBeNull()
            ->and($versions['v1.0']->published_at->isBefore($versions['v2.0']->published_at))->toBeTrue();

        $privacy = PolicyVersion::query()->where('policy_id', $policies['privacy']->getKey())->get();

        expect($privacy->where('state', PolicyVersionState::Published)->count())->toBe(1)
            ->and($privacy->where('state', PolicyVersionState::Superseded)->count())->toBe(1)
            ->and($privacy->every(fn (PolicyVersion $version): bool => ! $version->requires_consent))->toBeTrue();
    });
});

it('binds the house rules and the photo consent to events', function () {
    operationsInBrandForTest(function (): void {
        $policies = Policy::query()->get()->keyBy('slug');
        $live = Event::query()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole();
        $presale = Event::query()->where('slug', ShowcaseStage::Presale->slug(CarbonImmutable::now()))->sole();
        $concluded = Event::query()->where('slug', ShowcaseStage::Concluded->slug(CarbonImmutable::now()))->sole();
        $targets = fn (string $slug): array => PolicyBinding::query()->where('policy_id', $policies[$slug]->getKey())->where('kind', PolicyBindingKind::Event)->pluck('target_key')->sort()->values()->all();

        expect($targets('house-rules'))->toBe(collect([$presale->getKey(), $live->getKey()])->sort()->values()->all())
            ->and($targets('photo-consent'))->toBe(collect([$live->getKey(), $concluded->getKey()])->sort()->values()->all())
            ->and(PolicyBinding::query()->where('policy_id', $policies['terms']->getKey())->exists())->toBeFalse();
    });
});

it('records consents at the moments people could have given them, and a withdrawal on each path', function () {
    operationsInBrandForTest(function (): void {
        $policies = Policy::query()->get()->keyBy('slug');
        $version = fn (string $slug, string $label): PolicyVersion => PolicyVersion::query()->where('policy_id', $policies[$slug]->getKey())->where('version', $label)->sole();
        $terms1 = $version('terms', 'v1.0');
        $terms2 = $version('terms', 'v2.0');
        $photo = $version('photo-consent', 'v1.0');

        // Every log-in persona agreed to the current terms, so none lands on the consent screen.
        foreach (Persona::cases() as $persona) {
            $user = User::query()->where('email', $persona->email())->sole();

            expect(Consent::query()->where('subject_id', $user->getKey())->where('policy_version_id', $terms2->getKey())->whereNull('withdrawn_at')->exists())->toBeTrue($persona->value);
        }

        expect(Consent::query()->where('policy_version_id', $terms1->getKey())->count())->toBe(24)
            ->and(Consent::query()->where('policy_version_id', $terms2->getKey())->count())->toBe(67)
            ->and(Consent::query()->where('policy_version_id', $photo->getKey())->count())->toBe(14)
            // Nobody agreed before the text existed or before they joined.
            ->and(Consent::query()->get()->every(fn (Consent $consent): bool => $consent->granted_at->isAfter(PolicyVersion::query()->find($consent->policy_version_id)->published_at)))->toBeTrue();

        // The photo consent rests on consent: member 005 withdrew it herself, at once.
        $withdrawnPhoto = Consent::query()->where('policy_version_id', $photo->getKey())->whereNotNull('withdrawn_at')->get();

        expect($withdrawnPhoto)->toHaveCount(1)
            ->and($withdrawnPhoto->sole()->subject_id)->toBe(operationsMemberForTest(OperationsCompliance::PHOTO_WITHDRAWAL_MEMBER)->getKey());

        // The terms rest on the contract: two members asked, one request is still open, one was approved.
        $requests = DataSubjectRequest::query()->where('type', DataSubjectRequestType::ConsentWithdrawal)->get()->keyBy('subject_id');
        $pending = $requests[operationsMemberForTest(OperationsCompliance::TERMS_WITHDRAWAL_PENDING_MEMBER)->getKey()];
        $approved = $requests[operationsMemberForTest(OperationsCompliance::TERMS_WITHDRAWAL_APPROVED_MEMBER)->getKey()];

        expect($requests)->toHaveCount(2)
            ->and($pending->state)->toBe(DataSubjectRequestState::Received)
            ->and(Consent::query()->find($pending->consent_id)->withdrawn_at)->toBeNull()
            ->and($approved->state)->toBe(DataSubjectRequestState::Fulfilled)
            ->and($approved->closed_at)->not->toBeNull()
            ->and(Consent::query()->find($approved->consent_id)->withdrawn_at)->not->toBeNull();
    });
});

it('keeps retention rules for the brand that cannot purge the archived edition overnight', function () {
    $brand = showcaseBrandForTest();
    $rules = RetentionRule::query()->where('brand_id', $brand->getKey())->get()->keyBy('data_category');

    expect($rules->keys()->sort()->values()->all())->toBe(['registration.entry-condition-assertions', 'registration.registrant-details'])
        ->and($rules->where('active', false)->keys()->all())->toBe(['registration.registrant-details'])
        ->and($rules['registration.entry-condition-assertions']->clock_start)->toBe(RetentionClockStart::EventConcluded)
        // Nothing shorter than a year, so the edition that ended two years ago keeps what its owners keep.
        ->and($rules->every(fn (RetentionRule $rule): bool => $rule->retention_months >= 12))->toBeTrue();

    // The operator's own rules (audit trail 36 months, delivery log 12) stay the only ones for every brand.
    expect(RetentionRule::query()->whereNull('brand_id')->orderBy('data_category')->pluck('retention_months', 'data_category')->all())
        ->toBe(['compliance.audit-trail' => 36, 'messaging.delivery-log' => 12]);
});

it('opens data requests of showcase accounts: an export that is done, a refusal and three that wait', function () {
    $brand = showcaseBrandForTest();
    $subject = fn (Persona $persona): string => (string) User::query()->where('email', $persona->email())->sole()->getKey();
    $requests = DataSubjectRequest::query()->whereNot('type', DataSubjectRequestType::ConsentWithdrawal)->get();

    expect($requests)->toHaveCount(5)
        ->and($requests->pluck('filed_on_brand_id')->unique()->all())->toBe([$brand->getKey()]);

    // Anna's export ran for real on the sync queue and left an archive.
    $done = $requests->firstWhere('subject_id', $subject(Persona::Anna));

    expect($done->type)->toBe(DataSubjectRequestType::Export)
        ->and($done->state)->toBe(DataSubjectRequestState::Fulfilled)
        ->and($done->archive_path)->not->toBeNull()
        ->and($done->archive_expires_at->isFuture())->toBeTrue()
        ->and($done->closed_at)->not->toBeNull();

    // Emil could not be identified.
    $refused = $requests->firstWhere('subject_id', $subject(Persona::Emil));

    expect($refused->state)->toBe(DataSubjectRequestState::Refused)
        ->and($refused->reason_code)->toBe('identity-not-verified');

    // The rest was opened and not started: every module still owes its answer.
    $waiting = $requests->reject(fn (DataSubjectRequest $request): bool => in_array($request->state, [DataSubjectRequestState::Fulfilled, DataSubjectRequestState::Refused], true));

    expect($waiting)->toHaveCount(3)
        ->and($waiting->pluck('type')->map(fn (DataSubjectRequestType $type): string => $type->value)->sort()->values()->all())->toBe(['deletion', 'export', 'rectification'])
        ->and($waiting->every(fn (DataSubjectRequest $request): bool => $request->state === DataSubjectRequestState::Received && $request->deadline_at->isFuture()))->toBeTrue()
        ->and($waiting->every(fn (DataSubjectRequest $request): bool => $request->responses()->where('state', '!=', ModuleResponseState::Pending)->doesntExist() && $request->responses()->exists()))->toBeTrue();

    // The deletion did not run: the member is still the member the foundation made.
    $deletion = $waiting->firstWhere('type', DataSubjectRequestType::Deletion);
    $member = operationsMemberForTest(OperationsCompliance::DELETION_MEMBER);

    expect($deletion->subject_id)->toBe($member->getKey())
        ->and($member->state)->toBe(AccountState::Active)
        ->and($member->email)->toBe(ShowcasePeopleSeeder::memberEmail(OperationsCompliance::DELETION_MEMBER));
});

it('locks one account and gives two accounts the same name', function () {
    $locked = operationsMemberForTest(OperationsIdentity::LOCKED_MEMBER);
    $first = operationsMemberForTest(OperationsIdentity::MERGE_FIRST);
    $second = operationsMemberForTest(OperationsIdentity::MERGE_SECOND);

    expect($locked->state)->toBe(AccountState::Locked)
        ->and(User::query()->where('state', AccountState::Locked)->count())->toBe(1)
        ->and($first->name)->toBe($second->name)
        ->and($first->email)->not->toBe($second->email)
        ->and($first->username)->not->toBe($second->username)
        ->and($first->state)->toBe(AccountState::Active)
        ->and($second->state)->toBe(AccountState::Active)
        // Only the name moved: the foundation finds its members by address.
        ->and($second->email)->toBe(ShowcasePeopleSeeder::memberEmail(OperationsIdentity::MERGE_SECOND))
        ->and(User::query()->where('name', $first->name)->count())->toBe(2);

    // The person asked for the merge through Support.
    $request = SupportRequest::query()->where('user_id', $second->getKey())->sole();

    expect($request->message)->toContain($first->username)->toContain($second->username)
        ->and($request->state)->toBe(SupportRequestState::InProgress);
});

it('touches nothing that belongs to the operator', function () {
    $before = operationsOperatorWideSnapshotForTest();
    $after = operationsOperatorWideRowsForTest();

    expect($before)->not->toBeEmpty()
        ->and($before['policies:operator-wide'])->not->toBeEmpty()
        ->and($before['messaging_chain_stages'])->toHaveCount(1)
        ->and($before['messaging_notice_groups'])->toHaveCount(1);

    foreach ($before as $table => $rows) {
        expect($after[$table] ?? null)->toBe($rows, "{$table}: operator-wide rows changed");
    }

});

it('leaves its tables as they are on a second run', function () {
    $counts = operationsRowCountsForTest();
    $locked = User::query()->where('state', AccountState::Locked)->count();

    [$exitCode] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(0)
        ->and(operationsRowCountsForTest())->toBe($counts)
        ->and(User::query()->where('state', AccountState::Locked)->count())->toBe($locked);
});
