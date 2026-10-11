<?php

declare(strict_types=1);

use Konventix\Platform\Accounts\AccountMergeReport;

it('sums moved rows per module and label and keeps every conflict in order', function (): void {
    $report = new AccountMergeReport;

    $report->record('registration', 'Registrations', 2);
    $report->record('registration', 'Registrations', 1);
    $report->record('commerce', 'Orders', 3);
    $report->conflict('admission', 'Presence at an event', "Kept the surviving account's entry; the closed account's duplicate was removed.");
    $report->conflict('admission', 'Presence at an event', "Kept the surviving account's entry; the closed account's duplicate was removed.");

    expect($report->toArray())->toBe([
        'moved' => [
            ['module' => 'registration', 'what' => 'Registrations', 'count' => 3],
            ['module' => 'commerce', 'what' => 'Orders', 'count' => 3],
        ],
        'conflicts' => [
            ['module' => 'admission', 'what' => 'Presence at an event', 'resolution' => "Kept the surviving account's entry; the closed account's duplicate was removed."],
            ['module' => 'admission', 'what' => 'Presence at an event', 'resolution' => "Kept the surviving account's entry; the closed account's duplicate was removed."],
        ],
    ]);
});

it('carries a conflict detail only when one is given', function (): void {
    $report = new AccountMergeReport;

    $report->conflict('extensibility', 'API token issued by the closed account', 'Still active, review', 'Door scanner (ABC123)');
    $report->conflict('admission', 'Presence at an event', 'Kept.');

    expect($report->toArray()['conflicts'])->toBe([
        ['module' => 'extensibility', 'what' => 'API token issued by the closed account', 'resolution' => 'Still active, review', 'detail' => 'Door scanner (ABC123)'],
        ['module' => 'admission', 'what' => 'Presence at an event', 'resolution' => 'Kept.'],
    ]);
});

it('leaves out a label that moved nothing, so a redelivery reports nothing', function (): void {
    $report = new AccountMergeReport;

    $report->record('registration', 'Registrations', 0);

    expect($report->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('knows whether it is a preview', function (): void {
    expect((new AccountMergeReport)->isDryRun())->toBeFalse()
        ->and((new AccountMergeReport(dryRun: true))->isDryRun())->toBeTrue();
});

it('is a scoped binding, fresh for every request', function (): void {
    $first = app(AccountMergeReport::class);
    $first->record('fixture', 'Things', 1);

    expect(app(AccountMergeReport::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(AccountMergeReport::class)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('runs work that waits for the listeners last, or at once when nothing is collecting', function (): void {
    $log = [];
    $report = new AccountMergeReport;

    $report->afterListeners(function () use (&$log): void {
        $log[] = 'immediate';
    });
    $report->beginListeners();
    $report->afterListeners(function () use (&$log): void {
        $log[] = 'queued';
    });
    $log[] = 'listener';
    $report->finishListeners();

    expect($log)->toBe(['immediate', 'listener', 'queued']);
});

it('remembers the rows a module keeps on the closed account by kind', function (): void {
    $report = new AccountMergeReport;
    $report->keepOnClosedAccount('staffing.assignment', 'a1');
    $report->keepOnClosedAccount('staffing.assignment', 'a1');

    expect($report->keptOnClosedAccount('staffing.assignment'))->toBe(['a1'])
        ->and($report->keptOnClosedAccount('other'))->toBe([]);
});
