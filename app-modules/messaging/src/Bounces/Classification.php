<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Carbon\CarbonImmutable;

/**
 * The classifier's verdict on one mail (#562 §7.3). Pure data: attribution
 * and effects happen elsewhere. `referenceCandidates` are VERP details and
 * Message-ID local parts found in the mail — unverified strings, checked by
 * `BounceAttribution`. `diagnostic` is control-character free and at most
 * 500 characters.
 */
final readonly class Classification
{
    /**
     * @param  list<string>  $referenceCandidates
     */
    public function __construct(
        public BounceKind $kind,
        public ?string $source = null,
        public ?string $statusCode = null,
        public ?string $diagnostic = null,
        public ?string $finalRecipient = null,
        public array $referenceCandidates = [],
        public ?string $bounceMessageId = null,
        public ?CarbonImmutable $receivedAt = null,
    ) {}

    public function isBounce(): bool
    {
        return $this->kind === BounceKind::Hard || $this->kind === BounceKind::Soft;
    }
}
