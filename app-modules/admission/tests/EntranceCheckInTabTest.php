<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\IssueAdmissionToken;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Support\TicketReference;
use Konventix\Admission\Tokens\AdmissionTokenCodec;
use Konventix\Admission\Tokens\AdmissionTokenPayload;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The console Check-in tab (#328, spec §4.1, D-ENT-08): a code from a USB
 * scanner or the laptop camera is verified server-side for this event and
 * answered with the admission, so the existing check-in dialog can open.
 * Console account and URL come from Task 1.6's `entranceConsole()` and
 * `entranceConsoleUrl()` (the tab slug is `check-in`; a query string is
 * appended with `http_build_query`).
 *
 * @return array{event: array{eventId: string, dayId: string}, admission: Admission, token: string}
 */
function checkInTabTicket(Brand $brand): array
{
    ticketSigningKey($brand);
    $event = attendeeFixture($brand);
    $admission = Admission::factory()->assigned(ticketPerson()->id)->create(['event_id' => $event['eventId']]);

    return ['event' => $event, 'admission' => $admission, 'token' => app(IssueAdmissionToken::class)->current($admission)];
}

it('resolves a valid code of this event to its admission and writes nothing', function (): void {
    $brand = $this->withBrand();
    ['event' => $event, 'admission' => $admission, 'token' => $token] = checkInTabTicket($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);

    $this->actingAs($admin)
        ->postJson(entranceConsoleUrl($operator, $event['eventId'], 'check-in/resolve'), ['token' => $token])
        ->assertOk()
        ->assertExactJson(['admission_id' => $admission->id, 'reference' => TicketReference::of($admission->id)]);

    expect(CheckIn::withoutBrandScope()->count())->toBe(0);
});

it('answers the door\'s reason when the code cannot be used', function (): void {
    $brand = $this->withBrand();
    ['event' => $event, 'admission' => $admission, 'token' => $current] = checkInTabTicket($brand);
    $issuer = app(IssueAdmissionToken::class);
    $this->travel(1)->second(); // the nonce is derived from the issue second
    $issuer->rotate($admission->fresh()); // $current is now superseded

    $other = attendeeFixture($brand);
    $elsewhere = Admission::factory()->create(['event_id' => $other['eventId']]);
    $foreign = $issuer->current($elsewhere);

    $gone = Admission::factory()->create(['event_id' => $event['eventId']]);
    $goneToken = $issuer->current($gone);
    $gone->delete();

    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);
    $url = entranceConsoleUrl($operator, $event['eventId'], 'check-in/resolve');

    $cases = [
        'garbage' => ['KVX1.nope.body.sig', CheckInRejectionReason::InvalidSignature],
        'another event of the same brand' => [$foreign, CheckInRejectionReason::WrongEvent],
        'superseded' => [$current, CheckInRejectionReason::NonceSuperseded],
        'deleted admission' => [$goneToken, CheckInRejectionReason::UnknownAdmission],
    ];

    foreach ($cases as $label => [$token, $reason]) {
        $this->app->forgetScopedInstances();

        $response = $this->actingAs($admin)->postJson($url, ['token' => $token]);
        expect($response->status())->toBe(422, $label);
        $response
            ->assertExactJson(['reason' => $reason->value, 'message' => $reason->consoleSentence()])
            ->assertJsonPath('reason', $reason->value);
    }
});

it('answers token_expired for a code past its lifetime and invalid_signature for another brand\'s key', function (): void {
    $brand = $this->withBrand();
    ['event' => $event, 'admission' => $admission, 'token' => $token] = checkInTabTicket($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);
    $url = entranceConsoleUrl($operator, $event['eventId'], 'check-in/resolve');

    // Signed by a key that belongs to a different brand: this brand cannot verify it.
    $otherKey = app(RotateEntranceSigningKey::class)->handle(Brand::factory()->create()->getKey());
    $foreign = (new AdmissionTokenCodec)->encode(
        new AdmissionTokenPayload(
            admissionId: $admission->id,
            eventId: $event['eventId'],
            nonce: (string) Str::ulid(),
            issuedAt: now()->getTimestamp(),
            expiresAt: now()->addDays(30)->getTimestamp(),
            dayIds: [],
        ),
        $otherKey->kid,
        $otherKey->private_key,
    );

    $this->actingAs($admin)->postJson($url, ['token' => $foreign])
        ->assertStatus(422)
        ->assertExactJson([
            'reason' => CheckInRejectionReason::InvalidSignature->value,
            'message' => CheckInRejectionReason::InvalidSignature->consoleSentence(),
        ]);

    $this->app->forgetScopedInstances();

    // Derivation: a token lives IssueAdmissionToken::LIFETIME_DAYS (60) days, so
    // 61 days on the very same code is ours but stale.
    $this->travel(IssueAdmissionToken::LIFETIME_DAYS + 1)->days();

    $this->actingAs($admin)->postJson($url, ['token' => $token])
        ->assertStatus(422)
        ->assertExactJson([
            'reason' => CheckInRejectionReason::TokenExpired->value,
            'message' => CheckInRejectionReason::TokenExpired->consoleSentence(),
        ]);
});

it('refuses a token longer than 2048 characters before verifying it', function (): void {
    $brand = $this->withBrand();
    ['event' => $event] = checkInTabTicket($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);

    // Derivation: 2048 is the limit, so 2049 characters is the smallest refused input.
    $this->actingAs($admin)
        ->postJson(entranceConsoleUrl($operator, $event['eventId'], 'check-in/resolve'), ['token' => str_repeat('a', 2049)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token']);
});

it('needs a token', function (): void {
    $brand = $this->withBrand();
    ['event' => $event] = checkInTabTicket($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);

    $this->actingAs($admin)
        ->postJson(entranceConsoleUrl($operator, $event['eventId'], 'check-in/resolve'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token']);
});

it('is 403 without admission.check-in-attendees and 404 for another operator, for the page and the lookup', function (): void {
    $brand = $this->withBrand();
    ['event' => $event, 'token' => $token] = checkInTabTicket($brand);
    [$operator, $manager] = entranceConsole($brand);

    $this->actingAs($manager)->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in'))->assertForbidden();
    $this->actingAs($manager)->postJson(entranceConsoleUrl($operator, $event['eventId'], 'check-in/resolve'), ['token' => $token])->assertForbidden();

    $stranger = Operator::factory()->create();
    [$strangerOperator, $strangerAdmin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees'], $stranger, 'admin.elsewhere.test');

    $this->actingAs($strangerAdmin)->get(entranceConsoleUrl($strangerOperator, $event['eventId'], 'check-in'))->assertNotFound();
    $this->actingAs($strangerAdmin)->postJson(entranceConsoleUrl($strangerOperator, $event['eventId'], 'check-in/resolve'), ['token' => $token])->assertNotFound();
});

it('shows no guests until searched, then the matching tickets, ready for the dialog', function (): void {
    $brand = $this->withBrand();
    ['event' => $event, 'admission' => $admission] = checkInTabTicket($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);
    $reference = TicketReference::of($admission->id);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/entrance/CheckIn')
            ->where('event.id', $event['eventId'])
            ->where('tabs.current', 'check-in')
            ->where('attendees.data', [])
            ->where('openAdmissionId', null));

    $this->app->forgetScopedInstances();

    // One character is below the minimum: still nothing.
    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in').'?'.http_build_query(['search' => 'a']))
        ->assertInertia(fn (Assert $page) => $page->where('attendees.data', []));

    $this->app->forgetScopedInstances();

    // The reference as printed on the ticket finds it; `open` names the row
    // the page opens the dialog for, and is echoed only when it is a ULID.
    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in').'?'.http_build_query(['search' => $reference, 'open' => $admission->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('attendees.data', 1)
            ->where('attendees.data.0.admissionId', $admission->id)
            ->where('attendees.data.0.canCheckIn', true)
            ->where('openAdmissionId', $admission->id)
            ->where('filters.search', $reference));

    $this->app->forgetScopedInstances();

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'check-in').'?'.http_build_query(['search' => $reference, 'open' => '<script>']))
        ->assertInertia(fn (Assert $page) => $page->where('openAdmissionId', null));
});

it('sends a desk user who may only check guests in straight to this tab', function (): void {
    $brand = $this->withBrand();
    ['event' => $event] = checkInTabTicket($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId']))
        ->assertRedirect(entranceConsoleUrl($operator, $event['eventId'], 'check-in'));
});
