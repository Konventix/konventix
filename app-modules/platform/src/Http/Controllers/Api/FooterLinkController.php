<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\UpdateFooterLinks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\FooterLinkData;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Operators\OperatorContext;

/**
 * Replaces the brand's own footer list (the operator-wide list stays a
 * console matter): the brand is the route's, never the body's.
 */
final class FooterLinkController
{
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
}
