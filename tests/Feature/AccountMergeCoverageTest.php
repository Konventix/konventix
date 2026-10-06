<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Identity\Events\AccountsMerged;

/*
| #285 (spec B8, C2): a module that holds a person's rows — every module
| whose GDPR handler is registered — moves them when two accounts merge,
| through `Konventix\<Module>\Listeners\Move<Module>DataOnAccountsMerged`
| registered for `AccountsMerged`. A new module with a GDPR handler and no
| such listener fails here, which is the whole point: without it the
| merge would strand that module's rows on a closed account nobody can
| reach. An exception needs a reason in the allow-list.
*/

/** @return array<string, string> module => why it moves nothing */
function accountMergeCoverageAllowList(): array
{
    return [
        'extensibility' => 'api_tokens holds only issued_by_user_id / revoked_by_user_id — actor columns, which stay on a merge (spec B8 "Stay"); ReportApiTokensOnAccountsMerged lists the live ones as conflicts.',
    ];
}

/** @return list<string> StudlyCase module namespaces with a Move<Module>DataOnAccountsMerged listener */
function accountMergeCoverageListeningModules(): array
{
    $modules = [];

    foreach (Event::getRawListeners()[AccountsMerged::class] ?? [] as $listener) {
        $class = is_array($listener) ? ($listener[0] ?? null) : $listener;

        if (is_string($class) && preg_match('/^Konventix\\\\(\w+)\\\\Listeners\\\\Move\1DataOnAccountsMerged$/', $class, $match) === 1) {
            $modules[] = $match[1];
        }
    }

    return $modules;
}

it('moves the rows of every module that holds a person', function (): void {
    $listening = accountMergeCoverageListeningModules();
    $missing = [];

    foreach (app(GdprHandlerRegistry::class)->moduleNames() as $module) {
        if (array_key_exists($module, accountMergeCoverageAllowList())) {
            continue;
        }

        if (! in_array(Str::studly($module), $listening, true)) {
            $missing[] = $module;
        }
    }

    expect($missing)->toBe([], 'These modules have a GDPR handler but no Move<Module>DataOnAccountsMerged listener: '.implode(', ', $missing));
});

it('keeps the allow-list honest', function (): void {
    $registered = app(GdprHandlerRegistry::class)->moduleNames();
    $listening = accountMergeCoverageListeningModules();

    foreach (array_keys(accountMergeCoverageAllowList()) as $module) {
        expect($registered)->toContain($module)
            ->and($listening)->not->toContain(Str::studly($module));
    }
});

it('registers each merge listener once', function (): void {
    $listening = accountMergeCoverageListeningModules();

    expect($listening)->toBe(array_values(array_unique($listening)));
});
