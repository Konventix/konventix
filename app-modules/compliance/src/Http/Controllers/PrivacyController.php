<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Data\MyConsentData;
use Konventix\Compliance\Data\MyOutstandingPolicyData;
use Konventix\Compliance\Data\MySubjectRequestData;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Queries\MyConsentsQuery;
use Konventix\Compliance\Queries\MySubjectRequestsQuery;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * The account's privacy page: what this person has agreed to, when, and what
 * is still outstanding — the transparency half of Art. 7(1) GDPR, where the
 * controller must be able to *demonstrate* consent, and the data subject is
 * entitled to see the same record.
 *
 * Lives with the other account settings pages (`settings/Privacy`) the way
 * Messaging's notification preferences do: the shell is Identity's, the rows
 * are this module's (ADR-0003 — no module wiring in a central place).
 *
 * It is also where a person exercises Art. 15 and Art. 17: asking for their
 * data, or for its deletion, and downloading what came back while the
 * archive lasts.
 */
final class PrivacyController
{
    public function edit(Request $request, OutstandingConsents $outstanding, ActionDispatcher $dispatcher): Response
    {
        $subjectId = (string) $request->user()->getAuthIdentifier();

        // The consent rows stay brand-scoped — a consent is always recorded
        // in a brand context — but the version and policy behind one may be
        // operator-wide (GitLab #76), and a scoped eager load would hand this
        // page a null version to name (.ai/rules/app-modules-src.md).
        $consents = $dispatcher->query(MyConsentsQuery::class)
            ->with([
                'policyVersion' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)
                    ->with(['policy' => fn ($inner) => $inner->withoutGlobalScope(BrandScope::class)]),
            ])
            ->orderByDesc('granted_at')
            ->get();

        // Consents with a ConsentWithdrawal request already awaiting the
        // operator's decision (ADR-0050 §7/§8) — the page shows "pending"
        // instead of a button that would just open a second one.
        $requests = $dispatcher->query(MySubjectRequestsQuery::class);

        $pendingWithdrawalConsentIds = (clone $requests)
            ->where('type', DataSubjectRequestType::ConsentWithdrawal)
            ->whereIn('state', [DataSubjectRequestState::Received, DataSubjectRequestState::InProgress])
            ->pluck('consent_id')
            ->all();

        return Inertia::render('settings/Privacy', [
            'consents' => MyConsentData::ofConsents($consents, $pendingWithdrawalConsentIds),
            'outstanding' => MyOutstandingPolicyData::ofModels($outstanding->forSubject($subjectId)),
            // ConsentWithdrawal requests are excluded here: they already have
            // a home next to their consent above ("Withdrawal pending"),
            // and listing one here too would both duplicate it and mislabel
            // it — this list's type ternary in Privacy.vue only knows
            // export/deletion (ADR-0050 §7/§8).
            'requests' => MySubjectRequestData::ofModels((clone $requests)
                ->where('type', '!=', DataSubjectRequestType::ConsentWithdrawal)
                ->orderByDesc('created_at')
                ->get()),
            'openTypes' => (clone $requests)
                ->whereIn('state', [DataSubjectRequestState::Received, DataSubjectRequestState::InProgress])
                ->pluck('type')
                ->values()
                ->all(),
        ]);
    }
}
