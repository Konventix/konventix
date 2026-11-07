<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;
use Spatie\LaravelData\Data;

/**
 * One report in the token API's list (#683): the console inbox row without
 * anything the reporter wrote. The reporter is the masked stand-in, never the
 * unmasked contact (that is `support.view-reporter-contact` and audited on the
 * detail), and no text of the report is in a list: the reporter's words reach a
 * client only through the detail's labelled fields.
 */
final class SupportApiRequestData extends Data
{
    /**
     * @param  list<SupportCategory>  $categories
     */
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly ?string $filedOnBrandId,
        public readonly array $categories,
        public readonly SupportRequestState $state,
        public readonly ?string $release,
        public readonly string $reporterLabel,
        public readonly ?string $assignedToUserId,
        public readonly bool $isKnownIssue,
        public readonly ?string $externalReference,
        public readonly ?string $createdAt,
    ) {}

    public static function ofModel(SupportRequest $request): self
    {
        return new self(
            id: (string) $request->getKey(),
            reference: $request->reference(),
            filedOnBrandId: $request->filed_on_brand_id,
            categories: $request->categoryCases(),
            state: $request->state,
            release: $request->context->release,
            reporterLabel: $request->maskedReporter(),
            assignedToUserId: $request->assigned_to_user_id,
            isKnownIssue: $request->is_known_issue,
            externalReference: $request->external_reference,
            createdAt: $request->created_at?->toIso8601String(),
        );
    }
}
