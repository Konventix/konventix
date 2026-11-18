<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http;

use Illuminate\Validation\ValidationException;
use Konventix\Staffing\Exceptions\CrewTeamHeldByShifts;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Exceptions\RoleHasAssignments;
use Konventix\Staffing\Exceptions\RoleNameTaken;
use Konventix\Staffing\Exceptions\SeatCategoryGone;
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Exceptions\ShiftRoleUnavailableException;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Exceptions\TeamNameTaken;
use Throwable;

/**
 * An Action's refusal in the words of one sentence under the field it
 * belongs to. The console answers it as a form error and the token API as a
 * 422 with the same keys and sentences, so the two cannot drift: the Actions
 * decide, this only translates (ADR-0015).
 *
 * `ShiftVersionConflict` and `ShiftRoleGone` are not here: a stale edit is a
 * form error on `version` in the console and a 409 for an API caller, so each
 * surface answers those two itself.
 */
final class Refusals
{
    /**
     * @param  string  $roleField  the field a placement refusal belongs to (`userId`, `assignment`, `role`)
     * @param  bool  $onBehalf  a lead places someone else, so "you" would be wrong
     */
    public static function validation(Throwable $refusal, string $roleField = 'assignment', bool $onBehalf = false): ?ValidationException
    {
        $message = match (true) {
            $refusal instanceof TeamNameTaken => ['name' => __('This event already has a team of that name.')],
            $refusal instanceof TeamHasShifts => ['team' => __('Delete the team\'s shifts first.')],
            $refusal instanceof CrewTeamHeldByShifts => ['teamId' => __('This person still holds a shift of that team. Release it first.')],
            $refusal instanceof TeamGone => ['teamId' => __('That team no longer exists.')],
            $refusal instanceof ShiftOutsideEventSpan => ['startsAt' => __('The shift lies outside the event.')],
            $refusal instanceof RoleHasAssignments => ['roles' => __('A role still has people on it.')],
            // Names swapped between two roles pass `distinct` but collide
            // row by row as the Action renames them in turn.
            $refusal instanceof RoleNameTaken => ['roles' => __('Two roles of a shift cannot share a name.')],
            $refusal instanceof SeatCategoryGone => ['resourceTypeId' => __('That seating category no longer exists.')],
            $refusal instanceof NotABrandMember => ['userId' => __('That person is not a member of this brand.')],
            $refusal instanceof StaffingRefused => $refusal->reason === StaffingRefused::REASON_CANCELLED
                ? ['shift' => __('This shift is cancelled.')]
                : ['assignment' => __('This request is no longer open.')],
            $refusal instanceof ShiftRoleUnavailableException => [$roleField => self::unavailable($refusal, $onBehalf)],
            default => null,
        };

        return $message === null ? null : ValidationException::withMessages($message);
    }

    private static function unavailable(ShiftRoleUnavailableException $refusal, bool $onBehalf): string
    {
        return match ($refusal->reason) {
            ShiftRoleUnavailableException::REASON_FULL => __('This role is already full.'),
            ShiftRoleUnavailableException::REASON_NOT_PUBLISHED => __('This shift is not published yet.'),
            ShiftRoleUnavailableException::REASON_CANCELLED => __('This shift is cancelled.'),
            default => $onBehalf
                ? __('That person already holds a slot on this shift.')
                : __('You already hold a slot on this shift.'),
        };
    }
}
