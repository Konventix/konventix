<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Mail\TemplatedMail;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;
use Mockery;

/**
 * Who hears about a report, and what they are told (design §7).
 *
 * Two audiences, and the split is the design: the reporter gets a receipt
 * that is also, for a guest, the only key to their own request; the
 * operators get a notice on Support's **own** topic — never Commerce's
 * (D-SUP-06) — in addition to, not instead of, the out-of-band alert
 * (D-SUP-10).
 *
 * And who counts as "the operators" depends on where the report came from
 * (D-SUP-12): triage holders on the brand it was filed on, or, for a
 * console-filed report that has no brand at all, the accounts that can
 * reach the console.
 */
beforeEach(function (): void {
    RateLimiter::clear('support-report');
});

function supportNotices(string $templateKey): Collection
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    );
}

it('notifies exactly the members of stage one, not every triage holder of the brand', function (): void {
    $operator = supportOperator('admin.support-notices.test');

    // The suite's own brand already answers on the test host (TestCase);
    // giving it the operator is how the report reaches an admin origin
    // without a second brand claiming `localhost`.
    $brand = $this->withBrand();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();

    $triage = supportHolder($brand->id, [Permission::ViewRequests->value, Permission::TriageRequests->value], 'First desk');
    // Same brand, also able to triage: not in stage one, hears nothing at open.
    supportHolder($brand->id, [Permission::ViewRequests->value, Permission::TriageRequests->value], 'Second desk');
    supportEscalationStage($operator->getKey(), 1, [$triage->id]);

    Queue::fake();

    $this->postJson('/support/requests', supportSubmission([
        'categories' => ['purchase_affected'],
        'message' => 'The pay button does nothing and then the page reloads.',
    ]))->assertCreated();

    $notices = supportNotices('support.request-notice');
    $request = SupportRequest::query()->sole();

    // The topic's two default channels each produce their own envelope.
    expect($notices)->toHaveCount(2)
        ->and($notices->pluck('message.recipientId')->unique()->all())->toBe([$triage->id]);

    $first = $notices->first()->message;
    $payload = $first->payload->toArray();
    $adminBase = app(OperatorSettings::class)->adminBaseUrlForBrand($brand->id);

    expect($first->topicKey)->toBe('support.requests')
        ->and($first->urgent)->toBeTrue()
        ->and($payload['reference'])->toBe($request->reference())
        // `title` is the English catalog-key sentence (#338), not a rendered
        // one — `titleParams` carries what it needs, and the template
        // resolves both together, in the recipient's own locale.
        ->and($payload['title'])->toBe('New support request :reference · :categories')
        ->and($payload['titleParams'])->toBe(['reference' => $request->reference(), 'categories' => 'Purchase affected'])
        ->and($payload['detail'])->toContain('The pay button does nothing')
        ->and($payload['detail'])->toContain('Brand: '.$brand->slug)
        // Absolute, on the operator's own console origin — a relative
        // /admin path opens on whatever host the reader happens to be on.
        ->and($adminBase)->not->toBeNull()
        ->and($payload['url'])->toStartWith($adminBase.'/admin/support-requests/');
});

/**
 * D-SUP-12. A console-filed report has no brand to hold
 * `support.triage-requests` on, so the console's own gate answers instead.
 */
it('notifies the platform.access-admin holders for a report filed on the console', function (): void {
    $operator = supportOperator('admin.support-console.test');
    // The operator needs a brand for Messaging to book the notice on; the
    // report itself stays brandless.
    $brand = Brand::factory()->for($operator)->create();

    $admin = supportHolder($operator->getKey(), ['platform.access-admin'], 'Operator Admin');
    // A triage holder on a brand: not who a console report goes to.
    supportHolder($brand->id, [Permission::TriageRequests->value], 'Brand desk');

    Queue::fake();

    $this->actingAs($admin)
        ->postJson('http://admin.support-console.test/admin/support/requests', supportSubmission([
            'email' => null,
            'context' => ['url' => 'http://admin.support-console.test/admin/orders'],
        ]))
        ->assertCreated();

    $notices = supportNotices('support.request-notice');

    expect($notices->pluck('message.recipientId')->unique()->all())->toBe([$admin->id])
        ->and($notices->first()->message->brandId)->toBe($brand->id)
        ->and(SupportRequest::query()->sole()->filed_on_brand_id)->toBeNull();
});

it('warns rather than failing the report when nobody holds the capability', function (): void {
    $this->withBrand();
    Queue::fake();
    Log::spy();

    $this->postJson('/support/requests', supportSubmission())->assertCreated();

    expect(supportNotices('support.request-notice'))->toHaveCount(0)
        ->and(SupportRequest::query()->count())->toBe(1);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'reached nobody'))
        ->once();
});

/**
 * #338 fix round 1: proves the render pipeline crosses locales the way
 * `CompetitionNoticesTest`'s German-recipient/English-actor case does,
 * for `support.request-notice` — `title`/`titleParams` (SupportNoticeData)
 * resolved in the *recipient's* locale, not the reporting request's.
 * `SupportRequestOpened` is dispatched directly (skipping
 * `OpenSupportRequest`, the honeypot and the rate limiter, none of which
 * this test is about) so a `Mail::fake()` sees the real render.
 */
it('mails a German triage holder a German subject even when the reporting request ran in English', function (): void {
    $operator = supportOperator('admin.support-notices-locale.test');
    $brand = $this->withBrand();
    $brand->forceFill(['operator_id' => $operator->getKey(), 'locale' => 'de'])->save();

    $triage = supportHolder($brand->id, [Permission::ViewRequests->value, Permission::TriageRequests->value]);
    supportEscalationStage($operator->getKey(), 1, [$triage->id]);

    $request = SupportRequest::factory()
        ->filedOnBrand($brand->id)
        ->categories([SupportCategory::PurchaseAffected])
        ->create(['message' => 'The pay button does nothing on my phone.']);

    // The acting request's own locale — the bug this test guards against is
    // this leaking into the recipient's mail instead of the brand's.
    app()->setLocale('en');
    Mail::fake();

    event(new SupportRequestOpened(
        requestId: $request->getKey(),
        brandId: $brand->id,
        userId: null,
        categories: ['purchase_affected'],
        release: null,
    ));

    // `SupportRequestOpened` also triggers `AcknowledgeReporterOnRequestOpened`
    // (a second `TemplatedMail`, the guest's own receipt) — the closure
    // returns a plain bool rather than an `expect()` chain so a mismatch on
    // *that* mail is "not this one", not a thrown failure.
    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use ($request): bool {
        $subject = $mail->envelope()->subject ?? '';

        return str_contains($subject, 'Neue Support-Anfrage '.$request->reference())
            && ! str_contains($subject, 'New support request');
    });
});

/*
|--------------------------------------------------------------------------
| The reporter's receipt
|--------------------------------------------------------------------------
*/

it('sends a guest the receipt at the address they typed, with their own access link', function (): void {
    $brand = $this->withBrand();
    Queue::fake();

    $this->postJson('/support/requests', supportSubmission([
        'email' => 'Visitor@Example.TEST',
        // Consent is off: the receipt is sent anyway, because for a guest
        // it *is* the access to the request (design §7).
        'contactConsent' => false,
    ]))->assertCreated();

    $receipts = supportNotices('support.request-received');
    $request = SupportRequest::query()->sole();

    // No account behind the address, so no topic and exactly one envelope.
    expect($receipts)->toHaveCount(1);

    $message = $receipts->first()->message;
    $payload = $message->payload->toArray();

    expect($message->recipientId)->toBeNull()
        ->and($message->recipientEmail)->toBe('visitor@example.test')
        ->and($message->brandId)->toBe($brand->id)
        ->and($message->topicKey)->toBeNull()
        ->and($payload['reference'])->toBe($request->reference())
        ->and($payload['categories'])->toBe('Something does not work')
        ->and($payload['requestUrl'])->toContain($request->getKey())
        ->and($payload['accessNoteEn'])->toContain('30 days');
});

it('sends no receipt to a guest who left no address, and logs no warning (#531)', function (): void {
    $this->withBrand();
    Queue::fake();
    Log::spy();

    $this->postJson('/support/requests', supportSubmission([
        'email' => null,
        'contactConsent' => false,
    ]))->assertCreated();

    expect(supportNotices('support.request-received'))->toHaveCount(0);

    Log::shouldNotHaveReceived('warning', [
        Mockery::on(fn (mixed $message): bool => is_string($message) && str_contains($message, 'support receipt')),
        Mockery::any(),
    ]);
});

it('sends an account the receipt on the reporter topic, pointing at My support requests', function (): void {
    $brand = $this->withBrand();
    $user = supportRecipient($brand->id);
    Queue::fake();

    $this->actingAs($user)
        ->postJson('/support/requests', supportSubmission(['email' => null]))
        ->assertCreated();

    $receipts = supportNotices('support.request-received');
    $request = SupportRequest::query()->sole();

    // in-app, push (#433) and mail.
    expect($receipts)->toHaveCount(3);

    $message = $receipts->first()->message;

    // The address is resolved by Messaging from the recipient read model
    // rather than carried by the request — nothing copies the account's
    // address into the report or into the send.
    expect($message->recipientId)->toBe($user->id)
        ->and($message->recipientEmail)->toBe($user->email)
        ->and($message->topicKey)->toBe('support.request-updates')
        ->and($message->payload->toArray()['requestUrl'])
        ->toContain('/my/support-requests/'.$request->getKey());
});
