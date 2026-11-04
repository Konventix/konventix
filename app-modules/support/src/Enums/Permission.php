<?php

declare(strict_types=1);

namespace Konventix\Support\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;

/**
 * Support's capability catalogue (ADR-0013). Code, not data: which role
 * grants which capability is per-brand data managed through
 * spatie/laravel-permission, and `permissions:sync` materializes one row per
 * case here.
 *
 * Filing a report needs none of these. `OpenSupportRequest` is the module's
 * one public write and is open to guests — a report channel that required a
 * capability would be a report channel nobody can reach (ADR-0063).
 *
 * Reading a reporter's unmasked address or account is separated from seeing
 * the report itself on purpose, the same way Messaging separates "a message
 * was sent" from "this is what it said": the technical context is what
 * triage needs, the contact data is what a reply needs, and only the second
 * is personal data every time (design §11). Every unmasked view is audited
 * explicitly through `AuditRecorder` (§10.8).
 *
 * Managing the escalation stages is operator-only (#464): it decides whom the
 * whole instance pages, so no brand role may hold it. Since #649 AP4 the
 * stages are Messaging's chains (`messaging.manage-notice-chains`, granted
 * by migration to every role holding this one) and no page asks for it any
 * more; it stays the capability of the system-only retention purge and the
 * permission a rollback to 0.36 needs, until 0.39.0.
 */
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case ViewRequests = 'support.view-requests';
    case TriageRequests = 'support.triage-requests';
    case ViewReporterContact = 'support.view-reporter-contact';
    case ManageEscalation = 'support.manage-escalation';

    /**
     * Who is paged, in which order and after how long is an operator
     * decision about its whole instance (#464, D-ESC-01): never in a brand
     * role, refused on any brand-scoped role.
     */
    public static function operatorOnly(): array
    {
        return [self::ManageEscalation];
    }
}
