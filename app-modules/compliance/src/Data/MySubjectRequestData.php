<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One of the person's own export or deletion requests on their privacy page.
 * `downloadable` is whether this person can still fetch the archive, not
 * whether one was ever written: an expired archive is deleted, and offering
 * the button anyway would 404.
 */
#[TypeScript]
final class MySubjectRequestData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly DataSubjectRequestType $type,
        public readonly DataSubjectRequestState $state,
        public readonly ?string $openedAt,
        public readonly string $deadlineAt,
        public readonly bool $downloadable,
        public readonly ?string $archiveExpiresAt,
    ) {}

    public static function ofModel(DataSubjectRequest $request): self
    {
        return new self(
            (string) $request->getKey(),
            $request->type,
            $request->state,
            $request->created_at?->toIso8601String(),
            $request->deadline_at->toDateString(),
            $request->hasDownloadableArchive(),
            $request->archive_expires_at?->toDateString(),
        );
    }
}
