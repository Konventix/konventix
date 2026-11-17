<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Models\DataSubjectRequest;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One data-subject request in the console's queue. `subjectId` falls back to
 * the address for an email-only subject, which has no ULID (ADR-0050 section 3).
 * `daysLeft` is the statutory clock, the reason the queue exists.
 */
#[TypeScript]
final class SubjectRequestRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $subjectId,
        public readonly ?string $subjectName,
        public readonly ?string $subjectEmail,
        public readonly ?string $subjectUsername,
        public readonly string $brandName,
        public readonly DataSubjectRequestType $type,
        public readonly DataSubjectRequestState $state,
        public readonly string $deadlineAt,
        public readonly int $daysLeft,
        public readonly int $openModules,
    ) {}

    /**
     * @param  array<string, array{name?: string, email?: string, username?: string}>  $people  the directory's answer by account id
     * @param  array<string, string>  $brandNames  brand names by id
     * @param  array<string, int|string>  $pending  open module responses per request id
     */
    public static function ofRequest(DataSubjectRequest $request, array $people, array $brandNames, array $pending): self
    {
        return new self(
            (string) $request->getKey(),
            $request->subject_id ?? $request->subject_email,
            $people[$request->subject_id ?? '']['name'] ?? null,
            $request->subject_email ?? ($people[$request->subject_id ?? '']['email'] ?? null),
            $people[$request->subject_id ?? '']['username'] ?? null,
            $brandNames[$request->filed_on_brand_id] ?? '—',
            $request->type,
            $request->state,
            $request->deadline_at->toDateString(),
            (int) now()->startOfDay()->diffInDays($request->deadline_at->startOfDay(), false),
            (int) ($pending[$request->getKey()] ?? 0),
        );
    }
}
