<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * The capability catalogue this module owns (ADR-0013, SPEC.md
 * "Capabilities"). This is the source of truth for what Admission can grant;
 * role → permission assignment is per-brand data, not code.
 *
 * Door staff need a narrow set — `PrintBadge` and the check-in log — and
 * nothing else, which is why those are separate cases from the
 * management capabilities rather than folded into a single "manage
 * admissions" grant. The door devices check no user capability at all
 * (ADR-0033).
 *
 * Picked up by `permissions:sync` (ADR-0013); add a case and re-sync — never
 * create permission rows by hand.
 */
enum Permission: string
{
    case ViewAdmissions = 'admission.view-admissions';
    case AssignHolder = 'admission.assign-holder';
    case ReassignHolder = 'admission.reassign-holder';
    case ManageCheckpoints = 'admission.manage-checkpoints';
    case ViewCheckInLog = 'admission.view-check-in-log';
    case PrintBadge = 'admission.print-badge';
    // Per-event and per-ticket-type overrides of the badge rules (#759,
    // D-BDG-18). The brand's own rules are the operator's
    // (`platform.manage-brands`). Held by the Einlass desk like
    // `manage-checkpoints`.
    case ManageBadgeRules = 'admission.manage-badge-rules';
    // The console desk (attendee-list design §5, D-ATT-06, #329): the
    // attendee list plus checking a ticket in or out by hand. Separate
    // because the door never sees a name (ADR-0033) and this does. Operator
    // Admin and Brand Admin hold it through their full grants. Held by the
    // Einlass default role (#163); console entry is appended by Platform.
    case CheckInAttendees = 'admission.check-in-attendees';
}
