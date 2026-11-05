<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Konventix\Messaging\Dashboard\MailQuotaBudgets;
use Konventix\Messaging\Data\MailQuotaBudgetData;
use Konventix\Messaging\Data\TemplateCatalogueEntryData;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Messaging\Queries\TemplateOverridesQuery;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;

/**
 * What a brand's mail runs on, read only (#665): the template catalogue with
 * which keys the brand rewrote, and the sending budget. No template text and
 * no transport: no SMTP or IMAP setting is read, the budget is counts and
 * limits.
 */
final class MailSetupApiController
{
    #[Endpoint(
        summary: 'List the mail templates by key, with the locales and whether the brand overrode them; never their text',
        query: ['limit' => 'int'],
    )]
    #[Returns(list: true, data: TemplateCatalogueEntryData::class)]
    public function templates(Request $request, ActionDispatcher $dispatcher, TemplateRegistry $registry): JsonResponse
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // The Query first: `messaging.manage-message-templates`, narrowed to the console scope.
        $overridden = $dispatcher->query(TemplateOverridesQuery::class)
            ->where('brand_id', $brand->getKey())
            ->get(['template_key', 'locale'])
            ->groupBy('template_key')
            ->map(fn ($rows): array => $rows->map(fn (TemplateOverride $row): string => $row->locale)->values()->all());

        $limit = max(1, min((int) $request->query('limit', 50), 200));
        $templates = collect($registry->all())
            ->map(fn ($template): TemplateCatalogueEntryData => TemplateCatalogueEntryData::ofTemplate($template, array_values($overridden->get($template->key, []))))
            ->sortBy('key')
            ->values();

        // The catalogue is code, not a table: paged by key, the same cursor contract as a query.
        $cursor = CursorPaginator::resolveCurrentCursor();
        $after = $cursor?->parameter('key');
        $slice = $templates
            ->when(is_string($after), fn ($rows) => $rows->filter(fn (TemplateCatalogueEntryData $row): bool => $row->key > $after))
            ->take($limit + 1)
            ->values();

        $page = new CursorPaginator($slice, $limit, $cursor, ['path' => $request->url(), 'parameters' => ['key']]);
        $page->withQueryString();

        return ListEnvelope::from($page, fn (TemplateCatalogueEntryData $row): array => $row->toArray());
    }

    #[Endpoint(summary: 'Show the brand\'s mail sending budget: used and allowed per hour and per day')]
    #[Returns(shape: ['budgets' => [['key' => 'string', 'label' => 'string', 'shared' => 'bool', 'brandNames' => 'string[]', 'hourUsed' => 'int', 'hourLimit' => 'int', 'dayUsed' => 'int', 'dayLimit' => 'int', 'timezone' => 'string']]])]
    public function quota(Request $request, ActionDispatcher $dispatcher, MailQuotaBudgets $budgets): JsonResponse
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // Pure capability gate (`messaging.manage-sender-identity`); the settings are never read.
        $dispatcher->query(MailSettingsQuery::class);

        return response()->json(['data' => ['budgets' => array_map(
            static fn (MailQuotaBudgetData $budget): array => $budget->toArray(),
            $budgets->for([(string) $brand->getKey()], [(string) $brand->getKey() => $brand->name]),
        )]]);
    }
}
