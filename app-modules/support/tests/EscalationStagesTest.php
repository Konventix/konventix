<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\ConfiguredEscalationStage;
use Konventix\Support\Escalation\EscalationStage;
use Konventix\Support\Escalation\EscalationTargets;
use Konventix\Support\Lookups\EscalationStages;
use Konventix\Support\Lookups\RequestViewers;
use Konventix\Support\Lookups\TriageHolders;
use Konventix\Support\Models\SupportRequest;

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
        ->and($configured[0])->toEqual(new ConfiguredEscalationStage(1, 0, false, new EscalationTargets([$a])))
        ->and($configured[1])->toEqual(new ConfiguredEscalationStage(2, 45, false, new EscalationTargets([$b])));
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

it('resolves people, group members and role holders into one deduplicated list', function (): void {
    $named = supportEscalationDesk($this->brand->id, 'Desk A');
    $grouped = supportEscalationDesk($this->brand->id, 'Desk B');
    $holder = supportRoleMember($this->brand->id, 'Technik');
    $group = supportEscalationGroup($this->operator->getKey(), 'Night shift', [$grouped->id, $named->id]);
    supportEscalationStage($this->operator->getKey(), 1, [$named->id], groupIds: [$group->id], roleKeys: ['name:Technik']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    expect($this->stages->stageFor($request, 1)?->userIds)
        ->toEqualCanonicalizing([$named->id, $grouped->id, $holder->id]);
});

it('reaches the role holders of the filing brand only', function (): void {
    $other = Brand::factory()->for($this->operator)->create();
    $onA = supportRoleMember($this->brand->id, 'Technik');
    $onB = supportRoleMember($other->id, 'Technik');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Technik']);

    $requestA = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $requestB = SupportRequest::factory()->filedOnBrand($other->id)->create();

    expect($this->stages->stageFor($requestA, 1)?->userIds)->toBe([$onA->id])
        ->and($this->stages->stageFor($requestB, 1)?->userIds)->toBe([$onB->id]);
});

it('reaches the role holders of every operator brand for a console filing', function (): void {
    $other = Brand::factory()->for($this->operator)->create();
    $foreign = Brand::factory()->create(); // another operator
    $onA = supportRoleMember($this->brand->id, 'Technik');
    $onB = supportRoleMember($other->id, 'Technik');
    $stranger = supportRoleMember($foreign->id, 'Technik');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Technik']);

    $userIds = $this->stages->stageFor(SupportRequest::factory()->create(), 1)?->userIds;

    expect($userIds)->toEqualCanonicalizing([$onA->id, $onB->id])
        ->and($userIds)->not->toContain($stranger->id);
});

it('follows a role change without touching the stages', function (): void {
    supportRoleMember($this->brand->id, 'Support Desk', defaultKey: 'support.desk');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['default:support.desk']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    $added = supportRoleMember($this->brand->id, 'Support Desk', defaultKey: 'support.desk');
    expect($this->stages->stageFor($request, 1)?->userIds)->toContain($added->id);

    DB::table('model_has_roles')->where('model_id', $added->id)->delete();
    expect($this->stages->stageFor($request, 1)?->userIds)->not->toContain($added->id);
});

it('resolves a stale role key to nobody', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Gone']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    expect($this->stages->stageFor($request, 1)?->userIds)->toBe([]);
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
