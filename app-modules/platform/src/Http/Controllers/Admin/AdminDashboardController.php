<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Data\AttentionItemData;
use Konventix\Platform\Data\DashboardCardData;
use Konventix\Platform\Data\DashboardPeriodData;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * Operator console entry point (ADR-0029), since #503 the console
 * dashboard: today's operator counts and the `admin.dashboard` slot (the
 * operator zone, kept until 0.31.0), the period every trend card reads, the
 * module cards the viewer may read, and the "needs attention" list as a
 * deferred prop.
 *
 * Cross-brand counts use the explicit withoutBrandScope() escape hatch —
 * the hardened BrandScope returns nothing on this host otherwise, by design.
 * The cards fetch their own figures from their modules' endpoints; this
 * controller never learns what they are (ADR-0003, ADR-0004).
 *
 * The registries are singletons and may be constructor-injected; the
 * selection is scoped and is method-injected, because a controller instance
 * is kept on its route for the worker's lifetime under Octane.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class AdminDashboardController
{
    public function __construct(
        private readonly SlotRegistry $slots,
        private readonly DashboardCards $cards,
        private readonly AttentionRegistry $attention,
    ) {}

    public function __invoke(Request $request, OperatorContext $context, DashboardSelection $selection): Response
    {
        $scope = app(ConsoleScope::class);
        $user = $request->user();

        if ($user === null) {
            abort(403);
        }

        $actor = Actor::fromPrincipal($user);
        $brandIds = $selection->brandIds();
        $attentionOffered = $this->attention->providersFor($actor, $brandIds) !== [];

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
            'slots' => $this->slots->for('admin.dashboard', ['user' => $user])
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
            'period' => DashboardPeriodData::ofPeriod(DashboardPeriod::fromRequest($request, $selection->timezone())),
            'cards' => DashboardCardData::listOf($this->cards->visibleFor($brandIds)),
            'attentionOffered' => $attentionOffered,
            // Deferred (spec "Architecture"): the page paints first, the
            // providers' counts follow. Nothing to defer when no provider is
            // the viewer's to ask.
            'attention' => $attentionOffered
                ? Inertia::defer(fn (): array => AttentionItemData::listOf($this->attention->itemsFor($actor, $brandIds)))
                : [],
        ]);
    }
}
