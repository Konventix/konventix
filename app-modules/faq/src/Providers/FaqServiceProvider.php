<?php

declare(strict_types=1);

namespace Konventix\Faq\Providers;

use Konventix\Faq\Access\VisibleFaqEntries;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Faq\Support\FaqMarkdown;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 * Gateable (the base class default): a brand without FAQ has no `/help`, no
 * console entry and no hint on the support form (D-FAQ-02).
 */
class FaqServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'faq';
    }

    /**
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [DefaultRole::of('faq.editor', 'FAQ-Redaktion', ...Permission::cases())];
    }

    protected function registerBindings(): void
    {
        $this->app->scoped(FaqMarkdown::class);
    }

    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(module: 'faq', label: 'Help/FAQ', url: '/admin/faq', icon: 'circle-question-mark', order: 28, query: FaqCategoriesQuery::class, area: NavigationItem::AREA_ADMIN, group: 'help'),
        );
    }

    /**
     * The hint above the support form (D-FAQ-02). `static`, services resolved
     * inside: the registry is a boot-time singleton (`.ai/rules/providers.md`).
     */
    protected function registerSlots(): void
    {
        $this->app->make(SlotRegistry::class)->add(
            slot: 'support.form.before',
            module: 'faq',
            component: 'faq/SupportFormHint',
            props: static fn (array $context): array => [
                'visible' => app(VisibleFaqEntries::class)->hasAny(auth()->id() === null ? null : (string) auth()->id()),
                'href' => route('faq.index', [], false),
            ],
            order: 10,
        );
    }
}
