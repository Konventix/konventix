<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\UpdateOperatorSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\OperatorSettingsData;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\OperatorQuery;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Operator console: the operator's own settings (ADR-0029, ADR-0030).
 *
 * The operator being edited is always the one the admin host resolved — never
 * an id from the request. There is exactly one operator per host by
 * construction (ADR-0001), so a route parameter would be inventing a way to
 * edit a different one.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
class OperatorAdminController
{
    public function edit(OperatorSettings $settings, ActionDispatcher $dispatcher): Response
    {
        return Inertia::render('admin/settings/Operator', [
            'operator' => OperatorSettingsData::ofModel($this->operator($dispatcher)),
            // Not part of the form: the environment's cap on signups is
            // read-only here, and the page names it so a switch that has
            // no effect is explained rather than mysterious.
            'signupsForcedClosed' => $settings->signupsForcedClosed(),
            // D-MCP-06: the MCP host is set at install (like the API host),
            // so the page only names it; an empty host means no MCP at all.
            'mcpHost' => $this->operator($dispatcher)->mcp_host,
        ]);
    }

    public function update(OperatorSettingsData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UpdateOperatorSettings::class, $this->operator($dispatcher), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Operator settings updated.')]);

        return to_route('admin.settings.operator.edit');
    }

    /**
     * The route group already requires the operator host, so this is belt and
     * braces rather than a real branch — but returning 404 beats a null
     * dereference if that ever stops being true.
     */
    private function operator(ActionDispatcher $dispatcher): Operator
    {
        return $dispatcher->query(OperatorQuery::class)->first() ?? throw new NotFoundHttpException;
    }
}
