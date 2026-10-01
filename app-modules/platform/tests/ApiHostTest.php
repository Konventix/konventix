<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Platform\Actions\UpdateOperatorSettings;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Data\OperatorSettingsData;
use Konventix\Platform\Events\OperatorApiSwitched;
use Konventix\Platform\Operators\OperatorSettings;

it('resolves the operator by its API host and by nothing else', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.op.test', 'api_host' => 'api.op.test'])->save();
    $hosts = app(BrandHostResolver::class);

    expect($hosts->operatorForApiHost('api.op.test')?->is($operator))->toBeTrue()
        ->and($hosts->operatorForApiHost('admin.op.test'))->toBeNull()
        ->and($hosts->operatorForHost('api.op.test'))->toBeNull();
});

it('keeps the API on by default and audits the switch', function (): void {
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
