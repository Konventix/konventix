<?php

declare(strict_types=1);

namespace Konventix\Platform\Modules;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleModuleActivation;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A console page of a gateable module asked for while the module is switched
 * off for the brand(s) it would work on (#420). The admin host resolves no
 * brand, so the module gate cannot be route middleware there (ADR-0029);
 * each module's console asks `ModuleGate::isActiveForBrand()` itself and
 * throws this instead of a bare `abort(404)`.
 *
 * It stays a 404 — for the status, for `assertNotFound()`, and for the
 * exception handler, which never reports one — but on the admin host a page
 * request renders `admin/ModuleInactive`: what is off, and for an account
 * that may switch modules on, a link to the brand's module settings.
 * Anything else (a JSON request, a brand host) gets the framework's 404.
 *
 * Throw it only once the brand is known to be one this console user may
 * see: a row of a foreign or unknown brand stays a plain 404, or the hint
 * would confirm that the row exists.
 */
final class ModuleInactiveInConsole extends NotFoundHttpException
{
    public function __construct(public readonly string $module)
    {
        parent::__construct("Module [{$module}] is not active for this console scope.");
    }

    public function render(Request $request): ?Response
    {
        if ($request->expectsJson() || ! app(OperatorContext::class)->hasOperator()) {
            return null;
        }

        return Inertia::render('admin/ModuleInactive', [
            'module' => $this->module,
            'moduleLabel' => self::label($this->module),
            'settingsUrl' => $this->settingsUrl(),
        ])
            ->toResponse($request)
            ->setStatusCode(404);
    }

    /**
     * The module's name as the brand page's module list prints it.
     */
    public static function label(string $module): string
    {
        return implode(' ', array_map(ucfirst(...), explode('-', $module)));
    }

    /**
     * The selected brand's module settings — or, with nothing selected, the
     * one brand in scope, else the brand list — for an account that may
     * switch modules on; null for everybody else.
     */
    private function settingsUrl(): ?string
    {
        $user = auth()->user();

        // R3/R66: no row the notice is about — the operation's capability.
        if ($user === null || ! Actor::fromPrincipal($user)->can(UpdateBrandModules::capability())) {
            return null;
        }

        $brandIds = app(ConsoleScope::class)->brandIds();
        $brandId = app(ConsoleModuleActivation::class)->selectedBrandId()
            ?? (count($brandIds) === 1 ? $brandIds[0] : null);

        return $brandId === null
            ? route('admin.brands.index', absolute: false)
            : route('admin.brands.edit', $brandId, absolute: false).'#modules';
    }
}
