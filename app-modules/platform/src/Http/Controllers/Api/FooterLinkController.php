<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\UpdateFooterColumns;
use Konventix\Platform\Actions\UpdateFooterLinks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformFooterData;
use Konventix\Platform\Data\FooterColumnsData;
use Konventix\Platform\Data\FooterLinkData;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Queries\FooterColumnsQuery;
use Konventix\Platform\Queries\FooterLinksQuery;

/**
 * A brand's own footer (the operator-wide one stays a console matter): the link
 * list and the columns, read together and replaced one at a time. The brand is
 * the route's, never the body's. The columns hold footer blocks, validated by
 * the block types as the console's save does.
 */
final class FooterLinkController
{
    #[Endpoint(summary: 'Show a brand\'s own footer: its links and its columns')]
    #[Returns(data: PlatformFooterData::class)]
    public function show(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = (string) $request->attributes->get('brand')->getKey();

        $links = $dispatcher->query(FooterLinksQuery::class)->where('brand_id', $brandId)->inDisplayOrder()->get();
        $columns = $dispatcher->query(FooterColumnsQuery::class)->where('brand_id', $brandId)->orderBy('position')->get();

        return response()->json(['data' => PlatformFooterData::ofModels($links, $columns)->toArray()]);
    }

    #[Endpoint(summary: 'Replace the footer links of a brand', errors: ['validation_failed'], request: FooterLinksData::class)]
    #[Returns(shape: [['label' => 'string', 'kind' => 'string', 'url' => '?string', 'dialogKey' => '?string', 'opensInNewTab' => 'bool']])]
    public function __invoke(Request $request, ActionDispatcher $dispatcher, OperatorContext $context): JsonResponse
    {
        $request->merge(['brandId' => $request->attributes->get('brand')->getKey()]);

        $saved = $dispatcher->dispatch(UpdateFooterLinks::class, $context->current() ?? abort(404), FooterLinksData::from($request));

        return response()->json(['data' => array_map(
            fn (FooterLink $link): array => FooterLinkData::ofModel($link)->toArray(),
            $saved,
        )]);
    }

    #[Endpoint(summary: 'Replace the footer columns of a brand', errors: ['validation_failed'], request: FooterColumnsData::class)]
    #[Returns(data: PlatformFooterData::class)]
    public function columns(Request $request, ActionDispatcher $dispatcher, OperatorContext $context): JsonResponse
    {
        $brandId = (string) $request->attributes->get('brand')->getKey();
        $input = FooterColumnsData::validateAndCreate([...$request->all(), 'brandId' => $brandId]);

        $dispatcher->dispatch(UpdateFooterColumns::class, $context->current() ?? abort(404), $input);

        $links = $dispatcher->query(FooterLinksQuery::class)->where('brand_id', $brandId)->inDisplayOrder()->get();
        $columns = $dispatcher->query(FooterColumnsQuery::class)->where('brand_id', $brandId)->orderBy('position')->get();

        return response()->json(['data' => PlatformFooterData::ofModels($links, $columns)->toArray()]);
    }
}
