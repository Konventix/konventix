<?php

declare(strict_types=1);

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Settlement\Mollie\DryRunMollieApi;
use Konventix\Commerce\Settlement\Mollie\MollieApi;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Commerce\Settlement\Unzer\UnzerApi;
use Konventix\Platform\DryRun\DryRunBlocked;
use Konventix\Platform\DryRun\DryRunContext;

/**
 * #735: a dry run rolls the database back and closes every other door, once,
 * centrally: mail, notifications, queued work, files, outbound HTTP and the
 * payment providers. A route that declares `dryRunSafe` relies on this.
 */
final class DryRunProbeJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void {}
}

final class DryRunProbeNotification extends BaseNotification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}

function dryRunProbe(string $uri, Closure $body): void
{
    Route::middleware('api-v1')->prefix('v1')->post($uri, function () use ($body) {
        $body();

        return response()->json(['dry' => app(DryRunContext::class)->active()], 201);
    })->defaults('dryRunSafe', true);
}

it('is not active outside a dry run and tells an Action when it is', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    dryRunProbe('probe-ctx', fn () => null);

    $this->postJson(apiUrl('probe-ctx?dryRun=true'), [], apiHeaders($secret))->assertJsonPath('dry', true);
    $this->postJson(apiUrl('probe-ctx'), [], apiHeaders($secret))->assertJsonPath('dry', false);

    expect(app(DryRunContext::class)->active())->toBeFalse();
});

it('sends no mail, no notification and queues no job in a dry run', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Mail::fake();
    Notification::fake();
    Queue::fake();

    dryRunProbe('probe-out', function (): void {
        Mail::raw('hello', fn ($message) => $message->to('someone@example.test'));
        Notification::route('mail', 'someone@example.test')->notify(new DryRunProbeNotification);
        DryRunProbeJob::dispatch();
    });

    $this->postJson(apiUrl('probe-out?dryRun=true'), [], apiHeaders($secret))->assertStatus(201);

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
});

it('does the same work for real when it is not a dry run', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Queue::fake();

    dryRunProbe('probe-real', fn () => DryRunProbeJob::dispatch());

    $this->postJson(apiUrl('probe-real'), [], apiHeaders($secret))->assertStatus(201);

    Queue::assertPushed(DryRunProbeJob::class);
});

it('writes no file in a dry run and leaves the disks alone afterwards', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $disk = Storage::fake('local');
    $disk->put('kept.txt', 'x');

    dryRunProbe('probe-file', function (): void {
        Storage::disk('local')->put('written.txt', 'y');
        Storage::disk('local')->delete('kept.txt');
        expect(Storage::disk('local')->exists('kept.txt'))->toBeTrue();
    });

    $this->postJson(apiUrl('probe-file?dryRun=true'), [], apiHeaders($secret))->assertStatus(201);

    expect(Storage::disk('local')->exists('written.txt'))->toBeFalse()
        ->and(Storage::disk('local')->exists('kept.txt'))->toBeTrue();

    Storage::disk('local')->put('after.txt', 'z');
    expect(Storage::disk('local')->exists('after.txt'))->toBeTrue();
});

it('refuses an outbound HTTP request in a dry run with a 409', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    dryRunProbe('probe-http', fn () => Http::get('https://outside.example.test/'));

    $this->postJson(apiUrl('probe-http?dryRun=true'), [], apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('code', 'dry_run_blocked')->assertHeader('Konventix-Dry-Run', 'true');

    Http::fake(['*' => Http::response('ok')]);
    expect(Http::get('https://outside.example.test/')->body())->toBe('ok');
});

it('resolves a refusing payment provider API in a dry run, for every provider and call', function (): void {
    $context = app(DryRunContext::class);

    $context->run(function (): void {
        $calls = [
            StripeApi::class => fn (StripeApi $api) => $api->createRefund([]),
            MollieApi::class => fn (MollieApi $api) => $api->refundPayment('tr_1', [], 'key'),
            UnzerApi::class => fn (UnzerApi $api) => $api->refundPayment('p_1', 1.0, 'key'),
        ];

        foreach ($calls as $abstract => $call) {
            expect(fn () => $call(app($abstract)))->toThrow(DryRunBlocked::class);
        }
    });

    expect(app(MollieApi::class))->not->toBeInstanceOf(DryRunMollieApi::class);
});

it('lets an Action skip the outside part and say what it would have done', function (): void {
    $context = app(DryRunContext::class);

    expect($context->unlessDryRun(fn () => 'real', 'simulated'))->toBe('real')
        ->and($context->run(fn () => $context->unlessDryRun(fn () => 'real', 'simulated')))->toBe('simulated')
        ->and(fn () => $context->run(fn () => $context->refuseIfActive('a printer')))->toThrow(DryRunBlocked::class);
});
