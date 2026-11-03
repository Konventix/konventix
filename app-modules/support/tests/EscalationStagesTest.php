<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Messaging\Notices\ChainStages;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Notices\ResolvedChainStage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Lookups\RequestViewers;
use Konventix\Support\Lookups\TriageHolders;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Notices\RequestNoticeSubject;

/*
 * Which stage is "stage N" for a request, and whom it reaches (D-ESC-01,
 * -02, -08). Since #649 AP4 the stages are the operator's chain for
 * Support's notice type on Messaging's chains, resolved by `ChainStages`;
 * the rules asserted here are Support's and unchanged.
 */

/**
 * Stage `$position` of Support's chain as the tick would resolve it for this
 * request now, or null when the chain has no such stage for it.
 */
function supportStagesTestStageFor(SupportRequest $request, int $position): ?ResolvedChainStage
{
    $stages = app(ChainStages::class);
    $operatorId = $stages->operatorIdFor($request->filed_on_brand_id);

    foreach ($stages->effective((string) $operatorId, app(NoticeTypeRegistry::class)->get(RequestNoticeSubject::TYPE)) as $stage) {
        if ($stage->position === $position && $stage->appliesTo($request->filed_on_brand_id)) {
            return $stages->resolve($stage, (string) $operatorId, $request->filed_on_brand_id, now()->toImmutable());
        }
    }

    return null;
}

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalation-stages.test');
    $this->brand = Brand::factory()->for($this->operator)->create();
    // The suite's default brand predates this operator, so the "oldest brand" console fallback would pick it.
    app(OperatorContext::class)->set($this->operator);
});

it('returns the configured stages in order with their members', function (): void {
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();
    supportEscalationStage($this->operator->getKey(), 2, [$b], delay: 45, pause: false);
    supportEscalationStage($this->operator->getKey(), 1, [$a]);
    supportEscalationStage((string) Str::ulid(), 1, [(string) Str::ulid()]); // another operator

    $configured = app(ChainStages::class)->configured($this->operator->getKey(), RequestNoticeSubject::TYPE);

    expect($configured)->toHaveCount(2)
        ->and([$configured[0]->position, $configured[0]->delayMinutes, $configured[0]->pauseAtNight, $configured[0]->targets->userIds])->toBe([1, 0, false, [$a]])
        ->and([$configured[1]->position, $configured[1]->delayMinutes, $configured[1]->pauseAtNight, $configured[1]->targets->userIds])->toBe([2, 45, false, [$b]]);
});

it('answers a configured stage for a request, whichever brand of the operator it was filed on', function (): void {
    $a = (string) Str::ulid();
    supportEscalationStage($this->operator->getKey(), 1, [$a]);
    $other = Brand::factory()->for($this->operator)->create();

    foreach ([$this->brand, $other] as $brand) {
        $request = SupportRequest::factory()->filedOnBrand($brand->id)->create();
        expect(supportStagesTestStageFor($request, 1)?->userIds)->toBe([$a]);
    }

    expect(supportStagesTestStageFor(SupportRequest::factory()->create(), 1)?->userIds)->toBe([$a]); // console filing
});

it('answers null beyond the configured list (a list that shrank)', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [(string) Str::ulid()]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    expect(supportStagesTestStageFor($request, 2))->toBeNull()
        ->and(supportStagesTestStageFor($request, 0))->toBeNull();
});

it('resolves people, group members and role holders into one deduplicated list', function (): void {
    $named = supportEscalationDesk($this->brand->id, 'Desk A');
    $grouped = supportEscalationDesk($this->brand->id, 'Desk B');
    $holder = supportRoleMember($this->brand->id, 'Technik');
    $group = supportEscalationGroup($this->operator->getKey(), 'Night shift', [$grouped->id, $named->id]);
    supportEscalationStage($this->operator->getKey(), 1, [$named->id], groupIds: [$group->id], roleKeys: ['name:Technik']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    expect(supportStagesTestStageFor($request, 1)?->userIds)
        ->toEqualCanonicalizing([$named->id, $grouped->id, $holder->id]);
});

it('reaches the role holders of the filing brand only', function (): void {
    $other = Brand::factory()->for($this->operator)->create();
    $onA = supportRoleMember($this->brand->id, 'Technik');
    $onB = supportRoleMember($other->id, 'Technik');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Technik']);

    $requestA = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $requestB = SupportRequest::factory()->filedOnBrand($other->id)->create();

    expect(supportStagesTestStageFor($requestA, 1)?->userIds)->toBe([$onA->id])
        ->and(supportStagesTestStageFor($requestB, 1)?->userIds)->toBe([$onB->id]);
});

it('reaches the role holders of every operator brand for a console filing', function (): void {
    $other = Brand::factory()->for($this->operator)->create();
    $foreign = Brand::factory()->create(); // another operator
    $onA = supportRoleMember($this->brand->id, 'Technik');
    $onB = supportRoleMember($other->id, 'Technik');
    $stranger = supportRoleMember($foreign->id, 'Technik');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Technik']);

    $userIds = supportStagesTestStageFor(SupportRequest::factory()->create(), 1)?->userIds;

    expect($userIds)->toEqualCanonicalizing([$onA->id, $onB->id])
        ->and($userIds)->not->toContain($stranger->id);
});

it('follows a role change without touching the stages', function (): void {
    supportRoleMember($this->brand->id, 'Support Desk', defaultKey: 'support.desk');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['default:support.desk']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    $added = supportRoleMember($this->brand->id, 'Support Desk', defaultKey: 'support.desk');
    expect(supportStagesTestStageFor($request, 1)?->userIds)->toContain($added->id);

    DB::table('model_has_roles')->where('model_id', $added->id)->delete();
    expect(supportStagesTestStageFor($request, 1)?->userIds)->not->toContain($added->id);
});

it('resolves a stale role key to nobody', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Gone']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    expect(supportStagesTestStageFor($request, 1)?->userIds)->toBe([]);
});

describe('fallback without stages (D-ESC-08)', function (): void {
    it('is the operator’s admins at once, then the brand’s triage holders after 240 minutes with a night pause', function (): void {
        $admin = supportConsoleUser($this->operator);
        $desk = supportEscalationDesk($this->brand->id, 'Desk A');
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        $first = supportStagesTestStageFor($request, 1);
        $second = supportStagesTestStageFor($request, 2);

        expect([$first?->delayMinutes, $first?->pauseAtNight, $first?->userIds])->toBe([0, false, [$admin->id]])
            ->and([$second?->delayMinutes, $second?->pauseAtNight, $second?->userIds])->toBe([240, true, [$desk->id]])
            ->and(supportStagesTestStageFor($request, 3))->toBeNull();
    });

    it('has stage one only for a console filing', function (): void {
        $admin = supportConsoleUser($this->operator);
        $request = SupportRequest::factory()->create();

        expect(supportStagesTestStageFor($request, 1)?->userIds)->toBe([$admin->id])
            ->and(supportStagesTestStageFor($request, 2))->toBeNull();
    });

    it('is shadowed by a configured list', function (): void {
        $admin = supportConsoleUser($this->operator);
        $configured = (string) Str::ulid();
        supportEscalationStage($this->operator->getKey(), 1, [$configured]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        expect(supportStagesTestStageFor($request, 1)?->userIds)->toBe([$configured])->not->toContain($admin->id);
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

it('declares the escalation as a notice type that cannot be acknowledged (D-NTF-04)', function (): void {
    $type = app(NoticeTypeRegistry::class)->get(RequestNoticeSubject::TYPE);

    expect($type->topicKey)->toBe('support.requests')
        ->and($type->templateKey)->toBe('support.request-notice')
        ->and($type->subjectType)->toBe(RequestNoticeSubject::SUBJECT_TYPE)
        ->and($type->acknowledgeable)->toBeFalse()
        ->and($type->defaultChain)->toHaveCount(2)
        ->and($type->defaultChain[1]->brandOnly)->toBeTrue();
});
