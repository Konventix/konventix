<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Laravel\Octane\CurrentApplication;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0010: queued jobs carry the brand context and workers restore it before
 * handling. The payload is the thing under test, so these run against the
 * `database` driver rather than `sync` or `Queue::fake()` — both of which would
 * let the job see a context that dispatch left lying around in the same process.
 */
beforeEach(function (): void {
    config()->set('queue.default', 'database');

    BrandProbeJob::$observed = [];
});

/** Stand-in for any queued job dispatched out of a brand request. */
class BrandProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @var array<string, string|null> */
    public static array $observed = [];

    public function __construct(private readonly string $label) {}

    public function handle(BrandContext $context): void
    {
        self::$observed[$this->label] = $context->id();
    }
}

/**
 * Stand-in for a `sync`-queued job that itself dispatches another job
 * before returning (`IssueCreditNote` dispatching `GenerateCreditNoteDocument`
 * `afterCommit()`, mid-transaction, is the real shape) — proves the
 * propagator restores a *stack* of interrupted brands, one per nesting
 * level, not a single slot.
 */
class BrandSwitchingProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public static ?string $brandAfterInnerDispatch = null;

    public function __construct(private readonly string $switchToBrandId) {}

    public function handle(BrandContext $context): void
    {
        $context->set(Brand::query()->findOrFail($this->switchToBrandId));

        BrandProbeJob::dispatch('inner, dispatched under the switched brand');

        self::$brandAfterInnerDispatch = $context->id();
    }
}

/**
 * Records what a job would sign broadcasts with and which permission team its
 * Gate checks resolve against (#477: both must be the job's own, never a
 * previous job's on the same worker).
 */
class BrandSigningProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @var array<string, array{app_id: string, team: int|string|null}> */
    public static array $observed = [];

    public function __construct(private readonly string $label) {}

    public function handle(BroadcastManager $broadcasting, PermissionRegistrar $permissions): void
    {
        self::$observed[$this->label] = [
            'app_id' => (string) $broadcasting->driver('reverb')->getPusher()->getSettings()['app_id'],
            'team' => $permissions->getPermissionsTeamId(),
        ];
    }
}

/**
 * Throws unconditionally — proves the propagator restores the interrupted
 * brand on the *failure* path (`JobExceptionOccurred`), not only on the
 * happy-path `JobProcessed`, and that a failing job leaves the stack
 * balanced for whatever the caller dispatches next.
 */
class BrandFailingProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(BrandContext $context): void
    {
        throw new RuntimeException('BrandFailingProbeJob deliberately fails');
    }
}

/**
 * @return array<string, mixed>
 */
function queuedPayload(): array
{
    return json_decode((string) DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
}

function workOneJob(): void
{
    Artisan::call('queue:work', [
        'connection' => 'database',
        '--once' => true,
        '--sleep' => 0,
        '--tries' => 1,
    ]);
}

it('writes the brand into the payload of a job dispatched under a brand', function (): void {
    $brand = $this->withBrand();

    BrandProbeJob::dispatch('dispatched under a brand');

    expect(queuedPayload())->toHaveKey('brandId')
        ->and(queuedPayload()['brandId'])->toBe($brand->getKey());
});

it('restores the brand before the job handles, even in a worker that never saw the request', function (): void {
    $brand = $this->withBrand();

    BrandProbeJob::dispatch('restored');

    // The worker is a separate long-lived process; nothing of the dispatching
    // request survives into it but the payload.
    app(BrandContext::class)->forget();

    workOneJob();

    expect(BrandProbeJob::$observed)->toBe(['restored' => $brand->getKey()]);
});

it('clears the brand once the job is done, so it cannot leak into the next one', function (): void {
    $brand = $this->withBrand();

    BrandProbeJob::dispatch('first');
    app(BrandContext::class)->forget();

    BrandProbeJob::dispatch('second, dispatched with no brand');

    workOneJob();

    expect(BrandProbeJob::$observed['first'])->toBe($brand->getKey())
        ->and(app(BrandContext::class)->hasBrand())->toBeFalse();

    workOneJob();

    expect(BrandProbeJob::$observed['second, dispatched with no brand'])->toBeNull();
});

/**
 * #477: under Octane every request runs in a clone of the worker's base
 * application, and the brand `ResolveBrand` resolves lives in that clone's
 * scoped `BrandContext`. The payload hook is registered once, at boot, so it
 * must read the brand from the application that is current at dispatch time,
 * not from the one it was built with — or every job a brand request dispatches
 * reaches the worker without a brand (and the bell push signs with the empty
 * boot app id).
 */
it('writes the brand into the payload of a job dispatched inside an Octane request sandbox', function (): void {
    $brand = Brand::factory()->create();
    $base = app();

    // The worker's base application between requests: Octane flushes its
    // scoped instances after every operation (FlushTemporaryContainerInstances).
    $base->forgetScopedInstances();
    $sandbox = clone $base;
    CurrentApplication::set($sandbox);

    try {
        $sandbox->make(BrandContext::class)->set($brand);

        BrandProbeJob::dispatch('dispatched from an Octane request');
    } finally {
        CurrentApplication::set($base);
    }

    expect(queuedPayload()['brandId'] ?? null)->toBe($brand->getKey());
});

it('puts the signing client and permission team back once a branded job is done, so a brandless job after it cannot borrow them', function (): void {
    config([
        'broadcasting.connections.reverb.key' => 'boot-key',
        'broadcasting.connections.reverb.secret' => 'boot-secret',
        'broadcasting.connections.reverb.app_id' => '',
    ]);
    app(BroadcastManager::class)->purge('reverb');
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    BrandSigningProbeJob::$observed = [];

    $brand = Brand::factory()->create();
    $context = app(BrandContext::class);

    $context->set($brand);
    BrandSigningProbeJob::dispatch('branded');
    $context->forget();
    BrandSigningProbeJob::dispatch('brandless, after it on the same worker');

    workOneJob();
    workOneJob();

    expect(BrandSigningProbeJob::$observed)->toBe([
        'branded' => ['app_id' => $brand->getKey(), 'team' => $brand->getKey()],
        'brandless, after it on the same worker' => ['app_id' => '', 'team' => null],
    ])->and(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull();
});

it('dispatches without a brand rather than failing when none is in context', function (): void {
    app(BrandContext::class)->forget();

    BrandProbeJob::dispatch('unbranded');

    expect(queuedPayload())->not->toHaveKey('brandId');

    workOneJob();

    expect(BrandProbeJob::$observed)->toBe(['unbranded' => null])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('hands each job the brand it was dispatched under, not the one before it', function (): void {
    $context = app(BrandContext::class);
    $first = Brand::factory()->create();
    $second = Brand::factory()->create();

    $context->set($first);
    BrandProbeJob::dispatch('first brand');

    $context->set($second);
    BrandProbeJob::dispatch('second brand');

    $context->forget();

    workOneJob();
    workOneJob();

    expect(BrandProbeJob::$observed)->toBe([
        'first brand' => $first->getKey(),
        'second brand' => $second->getKey(),
    ]);
});

/**
 * Task 3 (mail-and-receipts) surfaced this on the `sync` queue specifically:
 * `IssueCreditNote` dispatches `GenerateCreditNoteDocument` `afterCommit()`
 * from inside a brand-scoped action. On `sync` — every test, and any
 * `QUEUE_CONNECTION=sync` deployment — `dispatch()` runs the job inline, in
 * the same process and the same call stack as the code that dispatched it.
 * The old `JobProcessed` handler cleared the brand outright, which wiped the
 * *dispatching* code's own ambient brand the moment the job it dispatched
 * finished — the next brand-owned row that code tried to create had none to
 * stamp. These run on `sync`, not `database`: the leaking-ambient bug only
 * exists when dispatch and handling share a call stack.
 */
it('restores the ambient brand once a job dispatched inline on the sync queue finishes', function (): void {
    config()->set('queue.default', 'sync');

    $a = $this->withBrand();

    BrandProbeJob::dispatch('inline under sync');

    expect(BrandProbeJob::$observed)->toBe(['inline under sync' => $a->getKey()])
        ->and(app(BrandContext::class)->id())->toBe($a->getKey());
});

it("restores each nested job's own interrupted brand, not the outermost one — a stack", function (): void {
    config()->set('queue.default', 'sync');

    $a = $this->withBrand();
    $b = Brand::factory()->create();

    BrandProbeJob::$observed = [];
    BrandSwitchingProbeJob::$brandAfterInnerDispatch = null;

    BrandSwitchingProbeJob::dispatch($b->getKey());

    expect(BrandProbeJob::$observed)->toBe(['inner, dispatched under the switched brand' => $b->getKey()])
        // Restored to $b — the brand interrupted by the *inner* dispatch —
        // not to $a, proving each nesting level restores its own frame.
        ->and(BrandSwitchingProbeJob::$brandAfterInnerDispatch)->toBe($b->getKey())
        // And once the outer job itself finishes, its own interrupted
        // brand ($a) comes back.
        ->and(app(BrandContext::class)->id())->toBe($a->getKey());
});

it('restores the interrupted brand after a sync-queued job throws, and leaves the stack balanced for the next job', function (): void {
    config()->set('queue.default', 'sync');

    $context = app(BrandContext::class);
    $a = $this->withBrand();
    $b = Brand::factory()->create();

    // Ambient is $a to start. Something is about to do a deliberate,
    // legitimate cross-brand aside under $b — the job's payload carries $b,
    // not $a — and that job blows up. The exception is caught right here,
    // at the dispatch site, the same shape `RefundOrder`'s PSP call or any
    // other synchronous afterCommit() dispatch is caught in production.
    $context->set($b);

    try {
        BrandFailingProbeJob::dispatch();

        test()->fail('Expected BrandFailingProbeJob to throw.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('BrandFailingProbeJob deliberately fails');
    }

    // Restored to $b — what was ambient at the moment this dispatch's
    // JobProcessing pushed — proving JobExceptionOccurred restores just
    // like JobProcessed does, not leaving the context null or stuck on
    // whatever the failed job's payload set.
    expect($context->id())->toBe($b->getKey());

    // Back to what the caller's own code is responsible for (here: undoing
    // its own aside), then prove the stack is not desynchronised by the
    // failure: a completely unrelated job dispatched next still carries and
    // restores its own brand correctly.
    $context->set($a);
    BrandProbeJob::$observed = [];

    BrandProbeJob::dispatch('after a failure, still correct');

    expect(BrandProbeJob::$observed)->toBe(['after a failure, still correct' => $a->getKey()])
        ->and($context->id())->toBe($a->getKey());
});
