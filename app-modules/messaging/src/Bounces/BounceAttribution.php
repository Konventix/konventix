<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Gdpr\AnonymisedAddress;
use Konventix\Messaging\Models\MessageRecord;

/**
 * Which of our deliveries a bounce belongs to (#562 D1, D6): the first
 * candidate whose signature verifies and whose mail-channel delivery row
 * still exists. No address-only fallback: the bounce address is public, so
 * an unverifiable bounce changes nothing. A delivery whose address an erasure
 * has replaced (`AnonymisedAddress`) attributes nothing either: recording it
 * would bring the person's data back and suppress the placeholder.
 */
final class BounceAttribution
{
    public function __construct(private readonly VerpToken $tokens) {}

    /**
     * @param  list<string>  $candidates
     */
    public function find(array $candidates): ?MessageRecord
    {
        foreach ($candidates as $candidate) {
            $messageId = $this->tokens->verify($candidate);

            if ($messageId === null) {
                continue;
            }

            $record = MessageRecord::withoutBrandScope()
                ->whereKey($messageId)
                ->where('channel', Channel::Mail)
                ->first();

            if ($record !== null && ! AnonymisedAddress::matches($record->recipient_email)) {
                return $record;
            }
        }

        return null;
    }
}
