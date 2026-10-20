<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Queries\SubjectRequestsQuery;

/**
 * The operator zone's data-subject request card (step-5 §6, R70): open
 * requests of the whole operator, how many are past their deadline, the
 * nearest deadline as a calendar day. The clock stands at 2026-11-02 10:00 UTC.
 */
function subjectRequestsCardUrl(): string
{
    return 'http://admin.dash-dsr.test/admin/dashboard/compliance/subject-requests';
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 10:00:00', 'UTC'));
});

it('counts open requests, the overdue ones and the nearest deadline, and ignores closed ones', function (): void {
    [, $handler] = dashboardConsoleOperator(['compliance.view-subject-requests'], 'admin.dash-dsr.test');
    DataSubjectRequest::factory()->create(['state' => DataSubjectRequestState::Received, 'deadline_at' => '2026-10-30']);
    DataSubjectRequest::factory()->create(['state' => DataSubjectRequestState::InProgress, 'deadline_at' => '2026-11-20']);
    DataSubjectRequest::factory()->create(['state' => DataSubjectRequestState::Fulfilled, 'deadline_at' => '2026-10-01']);

    dashboardCardResponse($handler, subjectRequestsCardUrl())
        ->assertOk()
        ->assertJson([
            'open' => 2,
            'overdue' => 1,
            'nearestDeadline' => '2026-10-30',
            'url' => '/admin/subject-requests',
        ]);
});

it('answers an empty queue with zeros and no deadline', function (): void {
    [, $handler] = dashboardConsoleOperator(['compliance.view-subject-requests'], 'admin.dash-dsr.test');

    dashboardCardResponse($handler, subjectRequestsCardUrl())
        ->assertOk()
        ->assertJson(['open' => 0, 'overdue' => 0, 'nearestDeadline' => null]);
});

it('refuses the figures without the capability and logs the denial', function (): void {
    Log::spy();
    [, $other] = dashboardConsoleOperator([], 'admin.dash-dsr.test');

    dashboardCardResponse($other, subjectRequestsCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(SubjectRequestsQuery::class);
});
