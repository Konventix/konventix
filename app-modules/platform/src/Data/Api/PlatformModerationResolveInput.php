<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Illuminate\Validation\Rule;
use Konventix\Platform\Enums\ReportResolution;
use Spatie\LaravelData\Data;

/**
 * The decision that closes every open report on one target through the token
 * API (#741), the console's own form: `upheld` or `dismissed`, what was done
 * (`resolution`: hidden or removed for a comment, subject_removed or
 * fields_reset for another module's subject, none), an optional reason that
 * the subject's owner may be shown, and for `fields_reset` the field keys of
 * the subject's `describe()->resettable`. Whether the pair fits the target is
 * `ResolveReport`'s decision, not this class's.
 */
final class PlatformModerationResolveInput extends Data
{
    /** @param  list<string>  $fields */
    public function __construct(
        public readonly string $decision,
        public readonly string $resolution,
        public readonly ?string $reason = null,
        public readonly array $fields = [],
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['upheld', 'dismissed'])],
            'resolution' => ['required', Rule::enum(ReportResolution::class)],
            // A reason that is sent but blank is no reason: refused, as in the console.
            'reason' => ['sometimes', 'filled', 'string', 'max:255', 'regex:/\S/'],
            'fields' => ['sometimes', 'array'],
            'fields.*' => ['string', 'max:32'],
        ];
    }
}
