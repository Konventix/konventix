<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Models\DataSubjectRequest;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The data-subject request the console's detail page is about. Instants are
 * ISO 8601 with the offset (#243); the statutory deadline is a day (Art.
 * 12(3), `OpenSubjectRequest`), so it goes out as one and the page prints it
 * with `formatCalendarDate()`.
 */
#[TypeScript]
final class SubjectRequestDetailData extends Data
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
        public readonly ?DeletionMode $mode,
        public readonly string $deadlineAt,
        public readonly ?string $openedAt,
        public readonly ?string $closedAt,
        public readonly ?string $reasonCode,
        public readonly ?string $archiveExpiresAt,
        public readonly bool $archiveAvailable,
    ) {}

    /**
     * @param  array{name?: string, email?: string, username?: string}|null  $person  the directory's answer for the subject
     * @param  array<string, string>  $brandNames  brand names by id
     */
    public static function ofRequest(DataSubjectRequest $request, ?array $person, array $brandNames): self
    {
        return new self(
            (string) $request->getKey(),
            $request->subject_id ?? $request->subject_email,
            $person['name'] ?? null,
            $request->subject_email ?? ($person['email'] ?? null),
            $person['username'] ?? null,
            $brandNames[$request->filed_on_brand_id] ?? '—',
            $request->type,
            $request->state,
            $request->mode,
            $request->deadline_at->toDateString(),
            $request->created_at?->toIso8601String(),
            $request->closed_at?->toIso8601String(),
            $request->reason_code,
            $request->archive_expires_at?->toIso8601String(),
            $request->hasDownloadableArchive(),
        );
    }
}
