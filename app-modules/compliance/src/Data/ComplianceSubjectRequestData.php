<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\DataSubjectRequest;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A data subject request as the token API answers it (#740): the queue's row
 * (the same facts the console list shows), and in a single request's answer
 * the per-module responses and the modules the fan-out never addressed. It
 * names the person (an account's name and email, within the token's reach, or
 * the address of an account-less subject), so a read is a personal-data read.
 * Never the archive: that is a separate, more privileged capability.
 */
final class ComplianceSubjectRequestData extends Data
{
    /**
     * @param  list<ComplianceSubjectRequestResponseData>|null  $responses  only in a single request's answer
     * @param  list<string>|null  $missingModules  only in a single request's answer
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $subjectId,
        public readonly ?string $subjectName,
        public readonly ?string $subjectEmail,
        public readonly ?string $brand,
        public readonly string $type,
        public readonly string $state,
        public readonly ?string $mode,
        public readonly string $deadlineAt,
        public readonly int $daysLeft,
        public readonly ?string $openedAt,
        public readonly ?string $closedAt,
        public readonly ?string $reasonCode,
        public readonly bool $archiveAvailable,
        public readonly ?int $openModules = null,
        #[DataCollectionOf(ComplianceSubjectRequestResponseData::class)]
        public readonly ?array $responses = null,
        public readonly ?array $missingModules = null,
    ) {}

    /**
     * @param  array{name: string, email: string, username: string}|null  $person  the directory's answer for an account subject
     * @param  list<ComplianceSubjectRequestResponseData>|null  $responses
     * @param  list<string>|null  $missingModules
     */
    public static function ofModel(DataSubjectRequest $request, ?string $brandSlug, ?array $person, ?int $openModules = null, ?array $responses = null, ?array $missingModules = null): self
    {
        return new self(
            id: (string) $request->getKey(),
            subjectId: $request->subject_id,
            subjectName: $person['name'] ?? null,
            subjectEmail: $request->subject_email ?? ($person['email'] ?? null),
            brand: $brandSlug,
            type: $request->type->value,
            state: $request->state->value,
            mode: $request->mode?->value,
            // The statutory deadline is a day (Art. 12(3)), not an instant.
            deadlineAt: $request->deadline_at->toDateString(),
            daysLeft: (int) now()->startOfDay()->diffInDays($request->deadline_at->startOfDay(), false),
            openedAt: $request->created_at?->toIso8601String(),
            closedAt: $request->closed_at?->toIso8601String(),
            reasonCode: $request->reason_code,
            archiveAvailable: $request->hasDownloadableArchive(),
            openModules: $openModules,
            responses: $responses,
            missingModules: $missingModules,
        );
    }
}
