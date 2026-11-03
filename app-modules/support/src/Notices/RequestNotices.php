<?php

declare(strict_types=1);

namespace Konventix\Support\Notices;

use Illuminate\Support\Str;
use Konventix\Support\Data\SupportNoticeData;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Links\SupportLinks;
use Konventix\Support\Models\SupportRequest;
use Throwable;

/**
 * The payload of `support.request-notice` for a new report (design §7),
 * shared by every stage of the escalation: stage two says exactly what
 * stage one said (D-ESC-07). Messaging's chain asks for it through
 * `RequestNoticeSubject` each time a stage fires.
 */
final class RequestNotices
{
    /** How much of the report the notice quotes (design §7). */
    private const int DETAIL_EXCERPT = 200;

    public function __construct(private readonly SupportLinks $links) {}

    public function opened(SupportRequest $request): SupportNoticeData
    {
        return $this->notice($request, Str::limit($request->message, self::DETAIL_EXCERPT));
    }

    /**
     * The copy Messaging keeps on the notice row (#649 AP4): the same notice
     * without a word of what the reporter typed. Every stage builds its
     * payload fresh through `RequestNoticeSubject::payload()`, so the stored
     * copy only shows where Messaging prints a notice by itself (a daily
     * summary, should an operator switch the type to one) — and a GDPR
     * erasure of the report (`SupportGdprHandler`) never has to chase the
     * reporter's text into Messaging's tables.
     *
     * Its link falls back to the console path when the console's URL cannot
     * be built: that is exactly the failure a stage rolls back and the tick
     * retries, and the retry needs the notice row this copy goes into — so
     * the raise must not be lost to it.
     */
    public function raised(SupportRequest $request): SupportNoticeData
    {
        try {
            $url = $this->links->consoleUrl($request);
        } catch (Throwable) {
            $url = route('admin.support.requests.show', ['supportRequest' => (string) $request->getKey()], absolute: false);
        }

        return $this->notice($request, null, $url);
    }

    private function notice(SupportRequest $request, ?string $excerpt, ?string $url = null): SupportNoticeData
    {
        $reference = $request->reference();
        $categories = $this->categoryLabels($request);

        $detail = implode(' ', array_filter([
            $excerpt,
            $excerpt === null ? null : '—',
            __('Brand: :brand.', ['brand' => $request->context->brand ?? __('unknown')]),
            $request->context->route === null ? null : __('Route: :route.', ['route' => $request->context->route]),
            $request->context->release === null ? null : __('Release: :release.', ['release' => $request->context->release]),
        ]));

        return new SupportNoticeData(
            reference: $reference,
            title: 'New support request :reference · :categories',
            titleParams: ['reference' => $reference, 'categories' => $categories],
            detail: $detail,
            url: $url ?? $this->links->consoleUrl($request),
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
