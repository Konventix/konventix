<?php

declare(strict_types=1);

namespace Konventix\Content\Data;

use Closure;
use Spatie\LaravelData\Data;

/**
 * The body of `POST entries/{id}:publish` (#663).
 *
 * `publishedAt` is an ISO-8601 instant with an offset (`2026-12-01T18:00:00+01:00`
 * or `Z`), the shape the console sends (#246): a moment in the future schedules,
 * none or a past one publishes now.
 *
 * `notify` is the operator's decision of 2026-11-05, and the reverse of the
 * console's: **publishing through the API sends no mail unless the call says
 * `notify: true`.** Only a JSON `true` counts, so a missing key, `null`, `false`
 * and anything a client might mean as "yes" but is not a boolean (`1`, `"true"`)
 * all publish silently; the last two are refused as invalid rather than guessed
 * at, so the caller learns that their mail did not go out. `true` on an
 * announcement mails the whole notification audience (members, registrants or
 * admitted) once, the in-app notice included; on news and pages it does
 * nothing. A scheduled entry keeps the choice and mails, or not, when it goes
 * live.
 */
final class EntryPublishInput extends Data
{
    public function __construct(
        public readonly ?string $publishedAt = null,
        public readonly ?bool $notify = null,
    ) {}

    /**
     * @return array<string, list<string|Closure>>
     */
    public static function requestRules(): array
    {
        return [
            'publishedAt' => ['nullable', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:sp'],
            'notify' => ['nullable', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_bool($value)) {
                    $fail(__('Send true or false, or leave it out.'));
                }
            }],
        ];
    }

    /**
     * The only place the API's default lives: mail goes out for an explicit
     * `true` and for nothing else.
     */
    public function notifies(): bool
    {
        return $this->notify === true;
    }
}
