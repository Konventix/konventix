<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Admission\Actions\IssueBadge;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Queries\BadgeAdmissionQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Prints a badge from the operator console (D-ADM-05). A GET on purpose: the
 * PDF opens inline in the browser's print dialog; `IssueBadge` records the
 * issuance (reprint detection) as it renders.
 *
 * The ticket is read through `BadgeAdmissionQuery` first (ADR-0015, addendum
 * §3.3): an account without `admission.print-badge` reads 403 whatever it
 * asks for, and a ticket outside the console scope reads 404 before anything
 * is written — never somebody else's badge with a holder name of the
 * caller's choosing (#329 final review I2). Then `IssueBadge` is dispatched.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class BadgeController
{
    use ResolvesConsoleRows;

    public function show(Request $request, string $admission, ActionDispatcher $dispatcher): SymfonyResponse
    {
        $model = $this->resolveAdmission($dispatcher, BadgeAdmissionQuery::class, $admission);

        /** @var string $bytes */
        $bytes = $dispatcher->dispatch(
            IssueBadge::class,
            $model,
            (string) ($request->user() ?? abort(401))->getAuthIdentifier(),
            $request->string('holder_name')->toString() ?: null,
        );

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="badge-%s.pdf"', $model->id),
        ]);
    }
}
