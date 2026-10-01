<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Platform\Actions\UpdateOperatorSettings;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Data\OperatorSettingsData;
use Konventix\Platform\Events\OperatorApiSwitched;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\OperatorSettings;

it('resolves the operator by its API host and by nothing else', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.op.test', 'api_host' => 'api.op.test'])->save();
    $hosts = app(BrandHostResolver::class);

    expect($hosts->operatorForApiHost('api.op.test')?->is($operator))->toBeTrue()
        ->and($hosts->operatorForApiHost('admin.op.test'))->toBeNull()
        ->and($hosts->operatorForHost('api.op.test'))->toBeNull();
});

it('keeps the API on by default and announces the switch', function (): void {
    Event::fake([OperatorApiSwitched::class]);
    $operator = instanceOperator();

    expect(app(OperatorSettings::class)->apiEnabled($operator))->toBeTrue();

    $data = OperatorSettingsData::from([...OperatorSettingsData::ofModel($operator)->toArray(), 'apiEnabled' => false]);
    app(UpdateOperatorSettings::class)->handle($operator, $data);

    expect(app(OperatorSettings::class)->apiEnabled($operator->refresh()))->toBeFalse();
    Event::assertDispatched(OperatorApiSwitched::class, fn (OperatorApiSwitched $e): bool => $e->enabled === false);
});

it('refuses an API host that equals the admin host at install', function (): void {
    $this->artisan('konventix:install', [
        '--operator-name' => 'Op', '--admin-host' => 'same.test', '--api-host' => 'same.test',
        '--admin-email' => 'a@b.test', '--brand-name' => 'B', '--brand-domain' => 'b.test',
    ])->assertFailed();
});

it('announces nothing when the API switch is saved unchanged', function (): void {
    Event::fake([OperatorApiSwitched::class]);
    $operator = instanceOperator();

    app(UpdateOperatorSettings::class)->handle($operator, OperatorSettingsData::ofModel($operator));

    Event::assertNotDispatched(OperatorApiSwitched::class);
});

it('refuses an API host that an existing brand domain already uses', function (): void {
    $operator = instanceOperator();
    Brand::factory()->create(['operator_id' => $operator->getKey()])
        ->domains()->create(['host' => 'taken.test', 'is_primary' => true]);

    $this->artisan('konventix:install', [
        '--operator-name' => $operator->name, '--admin-host' => 'admin.new.test', '--api-host' => 'taken.test',
        '--admin-email' => 'a@b.test',
    ])->assertFailed();
});

it('persists the API host at install and never overwrites it on a re-run', function (): void {
    putenv('KONVENTIX_ADMIN_PASSWORD=secret-pass-123');
    $args = ['--operator-name' => 'Op', '--admin-host' => 'admin.new.test', '--admin-email' => 'a@b.test'];

    $this->artisan('konventix:install', [...$args, '--api-host' => 'api.new.test'])->assertSuccessful();
    $this->artisan('konventix:install', [...$args, '--api-host' => 'api.other.test'])->assertSuccessful();

    expect(Operator::query()->where('name', 'Op')->sole()->api_host)->toBe('api.new.test');
    putenv('KONVENTIX_ADMIN_PASSWORD');
});
