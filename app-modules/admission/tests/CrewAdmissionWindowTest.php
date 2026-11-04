<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\FetchLabelJobs;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\RequestLabelReprint;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Support\CrewValidityWindow;
use Konventix\Admission\Support\EvaluateAdmissionValidity;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Events\ShiftChanged;

/**
 * #134, second half: a crew badge carries the validity window of its shift
 * (plus a grace) and follows the shift when it moves. Release stays the hard
 * stop, also for a reprint and a label already queued (D-BDG-09).
 */
function crewAccepted(string $assignmentId, string $shiftId, string $brandId, string $eventId, string $userId, string $startsAt, string $endsAt): AssignmentAccepted
{
    return new AssignmentAccepted($assignmentId, $shiftId, 'role-1', $eventId, $brandId, $userId, 'crew', $startsAt, $endsAt, now()->toIso8601String());
}

it('issues the badge with the shift window widened by the grace', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $start = now()->addDay()->startOfHour();
    $end = $start->copy()->addHours(4);

    $shiftId = (string) Str::ulid();
    event(crewAccepted('asg-w1', $shiftId, $brand->getKey(), $eventId, (string) Str::ulid(), $start->toIso8601String(), $end->toIso8601String()));

    $admission = Admission::query()->where('assignment_id', 'asg-w1')->sole();
    expect($admission->shift_id)->toBe($shiftId)
        ->and($admission->valid_from->equalTo($start->copy()->subMinutes(CrewValidityWindow::GRACE_MINUTES)))->toBeTrue()
        ->and($admission->valid_until->equalTo($end->copy()->addMinutes(CrewValidityWindow::GRACE_MINUTES)))->toBeTrue();

    $evaluate = new EvaluateAdmissionValidity;
    expect($evaluate->handle($admission, $start->copy()->subMinutes(CrewValidityWindow::GRACE_MINUTES + 1)))->toBeFalse()
        ->and($evaluate->handle($admission, $start->copy()->subMinutes(30)))->toBeTrue()
        ->and($evaluate->handle($admission, $end->copy()->addMinutes(30)))->toBeTrue()
        ->and($evaluate->handle($admission, $end->copy()->addMinutes(CrewValidityWindow::GRACE_MINUTES + 1)))->toBeFalse();
});

it('keeps the window open for a caller that has no shift times', function (): void {
    $brand = $this->withBrand();

    $admission = app(IssueCrewAdmission::class)->handle('asg-w2', (string) Str::ulid(), $brand->getKey(), (string) Str::ulid(), 'crew');

    expect($admission->valid_from)->toBeNull()->and($admission->valid_until)->toBeNull();
});

it('moves the window of every live badge of a changed shift and no other', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $start = now()->addDay()->startOfHour();
    $end = $start->copy()->addHours(4);
    foreach (['asg-m1', 'asg-m2'] as $asg) {
        event(crewAccepted($asg, 'shift-m1', $brand->getKey(), $eventId, (string) Str::ulid(), $start->toIso8601String(), $end->toIso8601String()));
    }
    event(crewAccepted('asg-m3', 'shift-m2', $brand->getKey(), $eventId, (string) Str::ulid(), $start->toIso8601String(), $end->toIso8601String()));
    event(new AssignmentReleased('asg-m2', 'shift-m1', $eventId, $brand->getKey(), (string) Str::ulid(), 'released', now()->toIso8601String()));

    $newStart = $start->copy()->addDay();
    $newEnd = $newStart->copy()->addHours(6);
    $changed = new ShiftChanged('shift-m1', 'team-1', $eventId, $brand->getKey(), $newStart->toIso8601String(), $newEnd->toIso8601String(), now()->toIso8601String());
    event($changed);
    event($changed);

    $moved = Admission::query()->where('assignment_id', 'asg-m1')->sole();
    $released = Admission::query()->where('assignment_id', 'asg-m2')->sole();
    $other = Admission::query()->where('assignment_id', 'asg-m3')->sole();

    expect($moved->valid_from->equalTo($newStart->copy()->subMinutes(CrewValidityWindow::GRACE_MINUTES)))->toBeTrue()
        ->and($moved->valid_until->equalTo($newEnd->copy()->addMinutes(CrewValidityWindow::GRACE_MINUTES)))->toBeTrue()
        // A revoked badge is never brought back or touched by a shift move.
        ->and($released->state)->toBe(AdmissionState::Revoked)
        ->and($released->valid_from->equalTo($start->copy()->subMinutes(CrewValidityWindow::GRACE_MINUTES)))->toBeTrue()
        ->and($other->valid_from->equalTo($start->copy()->subMinutes(CrewValidityWindow::GRACE_MINUTES)))->toBeTrue();
});

it('lets a helper whose first shift ended still use the badge of the shift that runs', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $morning = now()->subHours(10)->startOfHour();
    event(crewAccepted('asg-t1', 'shift-t1', $brand->getKey(), $eventId, $userId, $morning->toIso8601String(), $morning->copy()->addHours(2)->toIso8601String()));
    event(crewAccepted('asg-t2', 'shift-t2', $brand->getKey(), $eventId, $userId, now()->subHour()->toIso8601String(), now()->addHours(3)->toIso8601String()));

    $evaluate = new EvaluateAdmissionValidity;
    expect($evaluate->handle(Admission::query()->where('assignment_id', 'asg-t1')->sole()))->toBeFalse()
        ->and($evaluate->handle(Admission::query()->where('assignment_id', 'asg-t2')->sole()))->toBeTrue();
});

it('refuses a label reprint for a revoked or out-of-window crew badge but not for a live one', function (): void {
    $brand = $this->withBrand();
    $scene = labelStationScene($brand);
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('admission:test'));
    $reprint = fn (Admission $a) => $dispatcher->dispatch(RequestLabelReprint::class, $a, $scene['station'], (string) Str::ulid());
    $crew = fn (string $asg, string $start, string $end) => tap(
        app(IssueCrewAdmission::class)->handle($asg, $scene['eventId'], $brand->getKey(), (string) Str::ulid(), 'crew', 'shift-r', $start, $end),
        fn () => null,
    );

    $live = $crew('asg-r1', now()->subHour()->toIso8601String(), now()->addHours(2)->toIso8601String());
    expect($reprint($live)->kind)->toBe(LabelJobKind::Reprint);

    $over = $crew('asg-r2', now()->subDays(2)->toIso8601String(), now()->subDays(2)->addHours(4)->toIso8601String());
    expect(fn () => $reprint($over))->toThrow(ValidationException::class);

    event(new AssignmentReleased('asg-r1', 'shift-r', $scene['eventId'], $brand->getKey(), (string) $live->holder_user_id, 'released', now()->toIso8601String()));
    expect(fn () => $reprint($live->refresh()))->toThrow(ValidationException::class);
});

it('never hands a station a label job of an admission revoked after it was queued', function (): void {
    $brand = $this->withBrand();
    $scene = labelStationScene($brand);
    $crew = app(IssueCrewAdmission::class)->handle('asg-f1', $scene['eventId'], $brand->getKey(), (string) Str::ulid(), 'crew');
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('admission:test'));
    $job = $dispatcher->dispatch(RequestLabelReprint::class, $crew, $scene['station'], (string) Str::ulid());
    $kept = $dispatcher->dispatch(RequestLabelReprint::class, $scene['admission'], $scene['station'], (string) Str::ulid());

    event(new AssignmentReleased('asg-f1', 'shift-f', $scene['eventId'], $brand->getKey(), (string) $crew->holder_user_id, 'released', now()->toIso8601String()));

    $fetched = $dispatcher->dispatch(FetchLabelJobs::class, LabelStation::query()->findOrFail($scene['station']->id));

    expect($fetched->pluck('id')->all())->toBe([$kept->id])
        ->and(LabelJob::query()->findOrFail($job->id)->status)->toBe(LabelJobStatus::Expired);
});
