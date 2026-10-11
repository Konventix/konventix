<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * Operator console entry point (ADR-0029). Cross-brand counts use the
 * explicit withoutBrandScope() escape hatch — the hardened BrandScope returns
 * nothing on this host otherwise, by design.
 *
 * Beyond its own counts the page is composed from the `admin.dashboard` UI
 * slot (ADR-0003 enforcement point 3), the same way the per-event dashboard
 * is: contributing modules decide what they show and compute their own props
 * from the viewing user, and this controller never learns what they are.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class AdminDashboardController
{
    public function __construct(private readonly SlotRegistry $slots) {}

    public function __invoke(Request $request, OperatorContext $context): Response
    {
        $scope = app(ConsoleScope::class);

        return Inertia::render('admin/Dashboard', [
            'operator' => [
                'name' => $context->current()?->name,
            ],
            // A brand user's console is their one active brand, not the
            // operator's whole estate: the page says so (#370).
            'brandName' => $scope->isOperatorUser() ? null : array_values($scope->brandNames())[0] ?? null,
            // Operator-wide counts are an operator user's view; a brand
            // user's dashboard is the slots alone (#163).
            'counts' => $scope->isOperatorUser() ? [
                'brands' => count($scope->brandIds()),
                'pages' => StaticPage::withoutBrandScope()->whereIn('brand_id', $scope->brandIds())->count(),
            ] : null,
            'slots' => $this->slots->for('admin.dashboard', ['user' => $request->user()])
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
        ]);
    }
}
