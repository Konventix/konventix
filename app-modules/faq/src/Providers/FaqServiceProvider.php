<?php

declare(strict_types=1);

namespace Konventix\Faq\Providers;

use Konventix\Faq\Access\VisibleFaqEntries;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Faq\Search\FaqCategorySearchSource;
use Konventix\Faq\Search\FaqEntrySearchSource;
use Konventix\Faq\Support\FaqMarkdown;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;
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

    /**
     * Questions and categories in the console search (#677, D-SRC-09), each
     * read through the Query of its own editor.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new FaqEntrySearchSource);
        $registry->add(new FaqCategorySearchSource);
    }

    /**
     * D-MCP-05 (ADR-0096): this module's `/v1` endpoints as MCP tools. Each line
     * is a decision about one endpoint — its name, and whether calling it is
     * destructive or idempotent (the hints a client shows its user).
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_faq_categories', 'faq', 'api.v1.faq.categories.index', 'List FAQ categories'),
            new McpToolSpec('create_faq_category', 'faq', 'api.v1.faq.categories.store', 'Create an FAQ category, or update the one with the same reference', null, true, true),
            new McpToolSpec('list_faq_entries', 'faq', 'api.v1.faq.entries.index', 'List FAQ entries'),
            new McpToolSpec('create_faq_entry', 'faq', 'api.v1.faq.entries.store', 'Create an FAQ entry, or update the one with the same reference', null, true, true),
            new McpToolSpec('update_faq_category', 'faq', 'api.v1.faq.categories.update', 'Change an FAQ category', 'Send every field again.', true, true),
            new McpToolSpec('delete_faq_category', 'faq', 'api.v1.faq.categories.destroy', 'Delete an FAQ category', 'With questions in it only when `withEntries` is true; they are deleted too.', true, true),
            new McpToolSpec('publish_faq_category', 'faq', 'api.v1.faq.categories.publish', 'Publish an FAQ category', null, false, true),
            new McpToolSpec('unpublish_faq_category', 'faq', 'api.v1.faq.categories.unpublish', 'Take an FAQ category off the help page', null, false, true),
            new McpToolSpec('reorder_faq_categories', 'faq', 'api.v1.faq.categories.order', 'Put the FAQ categories in order', 'Send every category id.', false, true),
            new McpToolSpec('update_faq_entry', 'faq', 'api.v1.faq.entries.update', 'Change an FAQ entry', 'Send every field again; `categoryId` moves it.', true, true),
            new McpToolSpec('delete_faq_entry', 'faq', 'api.v1.faq.entries.destroy', 'Delete an FAQ entry', null, true, true),
            new McpToolSpec('publish_faq_entry', 'faq', 'api.v1.faq.entries.publish', 'Publish an FAQ entry', null, false, true),
            new McpToolSpec('unpublish_faq_entry', 'faq', 'api.v1.faq.entries.unpublish', 'Take an FAQ entry off the help page', null, false, true),
            new McpToolSpec('reorder_faq_entries', 'faq', 'api.v1.faq.entries.order', 'Put the entries of an FAQ category in order', 'Send every entry id of the category.', false, true),
        );
    }
}
