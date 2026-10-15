<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\EscalationStage;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Queries\EscalationStages;
use Konventix\Support\Queries\RequestViewers;
use Konventix\Support\Queries\TriageHolders;

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalation-stages.test');
    $this->brand = Brand::factory()->for($this->operator)->create();
    // The suite's default brand predates this operator, so the "oldest brand" console fallback would pick it.
    app(OperatorContext::class)->set($this->operator);
    $this->stages = app(EscalationStages::class);
});

it('returns the configured stages in order with their members', function (): void {
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();
    supportEscalationStage($this->operator->getKey(), 2, [$b], delay: 45, pause: false);
    supportEscalationStage($this->operator->getKey(), 1, [$a]);
    supportEscalationStage((string) Str::ulid(), 1, [(string) Str::ulid()]); // another operator

    $configured = $this->stages->configured($this->operator->getKey());

    expect($configured)->toHaveCount(2)
        ->and($configured[0])->toEqual(new EscalationStage(1, 0, false, [$a]))
        ->and($configured[1])->toEqual(new EscalationStage(2, 45, false, [$b]));
});

it('answers a configured stage for a request, whichever brand of the operator it was filed on', function (): void {
    $a = (string) Str::ulid();
    supportEscalationStage($this->operator->getKey(), 1, [$a]);
    $other = Brand::factory()->for($this->operator)->create();

    foreach ([$this->brand, $other] as $brand) {
        $request = SupportRequest::factory()->filedOnBrand($brand->id)->create();
        expect($this->stages->stageFor($request, 1)?->userIds)->toBe([$a]);
    }

    expect($this->stages->stageFor(SupportRequest::factory()->create(), 1)?->userIds)->toBe([$a]); // console filing
});

it('answers null beyond the configured list (a list that shrank)', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [(string) Str::ulid()]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    expect($this->stages->stageFor($request, 2))->toBeNull()
        ->and($this->stages->stageFor($request, 0))->toBeNull();
});

describe('fallback without stages (D-ESC-08)', function (): void {
    it('is the operator’s admins at once, then the brand’s triage holders after 240 minutes with a night pause', function (): void {
        $admin = supportConsoleUser($this->operator);
        $desk = supportEscalationDesk($this->brand->id, 'Desk A');
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        $first = $this->stages->stageFor($request, 1);
        $second = $this->stages->stageFor($request, 2);

        expect($first)->toEqual(new EscalationStage(1, 0, false, [$admin->id], true))
            ->and($second)->toEqual(new EscalationStage(2, 240, true, [$desk->id], true))
            ->and($this->stages->stageFor($request, 3))->toBeNull();
    });

    it('has stage one only for a console filing', function (): void {
        $admin = supportConsoleUser($this->operator);
        $request = SupportRequest::factory()->create();

        expect($this->stages->stageFor($request, 1)?->userIds)->toBe([$admin->id])
            ->and($this->stages->stageFor($request, 2))->toBeNull();
    });

    it('is shadowed by a configured list', function (): void {
        $admin = supportConsoleUser($this->operator);
        $configured = (string) Str::ulid();
        supportEscalationStage($this->operator->getKey(), 1, [$configured]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        expect($this->stages->stageFor($request, 1)?->userIds)->toBe([$configured])->not->toContain($admin->id);
    });
});

describe('RequestViewers (D-ESC-09)', function (): void {
    it('lists the view-requests holders of the brand and of its operator', function (): void {
        $brandViewer = supportHolder($this->brand->id, [Permission::ViewRequests->value], 'Viewer');
        $operatorViewer = supportConsoleUser($this->operator);
        supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Triage only');

        expect(app(RequestViewers::class)->forBrand($this->brand->id))
            ->toEqualCanonicalizing([$brandViewer->id, $operatorViewer->id]);
    });

    it('lists only the console’s access-admin holders for a console filing', function (): void {
        $admin = supportConsoleUser($this->operator);
        supportHolder($this->brand->id, [Permission::ViewRequests->value], 'Viewer');

        expect(app(RequestViewers::class)->forBrand(null))->toBe([$admin->id]);
    });
});

it('keeps TriageHolders the one rule for who triages', function (): void {
    $admin = supportConsoleUser($this->operator);
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');

    expect(app(TriageHolders::class)->forOperator($this->operator->getKey()))->toBe([$admin->id])
        ->and(app(TriageHolders::class)->forBrand($this->brand->id))->toBe([$desk->id]);
});
