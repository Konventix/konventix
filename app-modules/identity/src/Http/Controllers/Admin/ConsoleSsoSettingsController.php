<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Identity\Actions\SaveConsoleOidcRoleMappings;
use Konventix\Identity\Actions\SaveConsoleOidcSettings;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\ConsoleSso\ConsoleRoleCatalog;
use Konventix\Identity\ConsoleSso\OidcDiscovery;
use Konventix\Identity\ConsoleSso\OidcSignInFailed;
use Konventix\Identity\Data\ConsoleOidcConnectionTestData;
use Konventix\Identity\Data\ConsoleOidcRoleMappingData;
use Konventix\Identity\Data\ConsoleOidcRoleMappingsData;
use Konventix\Identity\Data\ConsoleOidcRoleOptionData;
use Konventix\Identity\Data\ConsoleOidcSettingsData;
use Konventix\Identity\Data\ConsoleOidcStatusData;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Identity\Queries\ConsoleOidcRoleMappingsQuery;
use Konventix\Identity\Queries\ConsoleSsoRoleOptionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Settings › Console sign-in (#534, spec §6.3). ADR-0015 from the start:
 * reads through the two Queries (their capability is the page's), writes
 * through the two Actions; the controller only translates HTTP. The
 * capability is checked before validation on every write, so a person
 * without it gets 403, never a validation answer.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class ConsoleSsoSettingsController
{
    public function edit(ActionDispatcher $dispatcher, ConsoleOidcSettings $settings, OperatorContext $operators, ConsoleRoleCatalog $catalog): Response
    {
        $this->gate($dispatcher);
        $canEditMappings = $dispatcher->can(SaveConsoleOidcRoleMappings::class, new ConsoleOidcRoleMappingsData);
        $mappings = $canEditMappings ? $dispatcher->query(ConsoleOidcRoleMappingsQuery::class)->orderBy('group')->orderBy('created_at')->get() : collect();
        $roles = $canEditMappings ? $dispatcher->query(ConsoleSsoRoleOptionsQuery::class)->orderBy('name')->get() : collect();
        $operator = $operators->current() ?? throw new NotFoundHttpException;
        $operatorId = (string) $operator->getKey();
        $brandNames = $catalog->brandNames($operator);

        return Inertia::render('admin/settings/ConsoleSso', [
            'settings' => ConsoleOidcSettingsData::ofRow($settings->row()),
            'status' => ConsoleOidcStatusData::ofSettings($settings, route('console-oidc.callback')),
            'mappings' => $mappings
                ->map(fn (ConsoleOidcRoleMapping $mapping): ConsoleOidcRoleMappingData => ConsoleOidcRoleMappingData::ofModel($mapping))
                ->values()
                ->all(),
            'canEditMappings' => $canEditMappings,
            'canEditSettings' => $dispatcher->can(SaveConsoleOidcSettings::class),
            'roles' => $roles
                ->map(fn (Role $role): ConsoleOidcRoleOptionData => ConsoleOidcRoleOptionData::ofRole($role, $operatorId, $brandNames))
                ->values()
                ->all(),
        ]);
    }

    public function update(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->gate($dispatcher, SaveConsoleOidcSettings::class);
        $data = ConsoleOidcSettingsData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveConsoleOidcSettings::class, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Console sign-in saved.')]);

        return to_route('admin.settings.console-sso.edit');
    }

    public function updateMappings(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->gate($dispatcher, SaveConsoleOidcRoleMappings::class);
        $data = ConsoleOidcRoleMappingsData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveConsoleOidcRoleMappings::class, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group mapping saved.')]);

        return to_route('admin.settings.console-sso.edit');
    }

    /**
     * "Verbindung testen": the issuer typed into the form, or the one in
     * effect when it is blank. Fetches discovery and keys fresh; no sign-in.
     */
    public function test(Request $request, ActionDispatcher $dispatcher, ConsoleOidcSettings $settings, OidcDiscovery $discovery): JsonResponse
    {
        $this->gate($dispatcher);
        $validated = $request->validate(['issuer' => ['nullable', 'string', 'max:255', 'url:https']]);
        $issuer = is_string($validated['issuer'] ?? null) ? $validated['issuer'] : $settings->issuer();

        if ($issuer === null) {
            return response()->json(ConsoleOidcConnectionTestData::failed(__('Set an issuer first.')));
        }

        try {
            $probe = $discovery->probe($issuer);
        } catch (OidcSignInFailed) {
            // One sentence for every failure: the typed issuer must not let a
            // console admin tell "nothing listens there" from "it answered".
            return response()->json(ConsoleOidcConnectionTestData::failed(__('The connection test failed. Check the issuer URL and that the identity provider is reachable.')));
        }

        return response()->json(ConsoleOidcConnectionTestData::succeeded($probe['metadata'], $probe['keyCount']));
    }

    /**
     * The explicit gate every entry point passes first, so a person without
     * the capability gets 403 before validation, a probe or any read. The
     * console sign-in capability is the page's (the same one the Queries
     * declare); a write names its Action, whose own `authorize()` adds what
     * else it needs (`platform.manage-roles`, for the connection and the
     * mapping alike).
     *
     * @param  class-string<AuthorizingAction>|null  $write
     */
    private function gate(ActionDispatcher $dispatcher, ?string $write = null): void
    {
        $allowed = $write === null
            ? $dispatcher->canQuery(ConsoleOidcRoleMappingsQuery::class)
            : $dispatcher->can($write);

        if (! $allowed) {
            throw new AuthorizationDenied('This page is not allowed.');
        }
    }
}
