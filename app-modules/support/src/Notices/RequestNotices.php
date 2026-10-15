<?php

declare(strict_types=1);

namespace Konventix\Support\Notices;

use Illuminate\Support\Str;
use Konventix\Support\Data\SupportNoticeData;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Links\SupportLinks;
use Konventix\Support\Models\SupportRequest;

/**
 * The payload of `support.request-notice` for a new report (design §7),
 * shared by every stage of the escalation: stage two says exactly what
 * stage one said (D-ESC-07).
 */
final class RequestNotices
{
    /** How much of the report the notice quotes (design §7). */
    private const int DETAIL_EXCERPT = 200;

    public function __construct(private readonly SupportLinks $links) {}

    public function opened(SupportRequest $request): SupportNoticeData
    {
        $reference = $request->reference();
        $categories = $this->categoryLabels($request);

        $detail = implode(' ', array_filter([
            Str::limit($request->message, self::DETAIL_EXCERPT),
            '—',
            __('Brand: :brand.', ['brand' => $request->context->brand ?? __('unknown')]),
            $request->context->route === null ? null : __('Route: :route.', ['route' => $request->context->route]),
            $request->context->release === null ? null : __('Release: :release.', ['release' => $request->context->release]),
        ]));

        return new SupportNoticeData(
            reference: $reference,
            title: 'New support request :reference · :categories',
            titleParams: ['reference' => $reference, 'categories' => $categories],
            detail: $detail,
            url: $this->links->consoleUrl($request),
        );
    }

    private function categoryLabels(SupportRequest $request): string
    {
        $labels = array_map(
            fn (SupportCategory $category): string => $category->label(),
            $request->categoryCases(),
        );

        return $labels === [] ? __('No category') : implode(', ', $labels);
    }
}
