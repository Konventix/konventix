<?php

declare(strict_types=1);

namespace Konventix\Community\Exceptions;

use RuntimeException;

/**
 * A Connect rule said no (#655), with a sentence a person can read. The
 * refusals that would tell a requester something about the other person (a
 * block, a recent decline) all read as `unavailable`: ignoring somebody is
 * quiet by design.
 */
final class ConnectRefused extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }

    public static function unavailable(): self
    {
        return new self('unavailable', __('You cannot send this person a connection request right now.'));
    }

    public static function alreadyConnected(): self
    {
        return new self('connected', __('You are already connected.'));
    }

    public static function alreadyPending(): self
    {
        return new self('pending', __('Your request is already waiting for an answer.'));
    }

    public static function self(): self
    {
        return new self('self', __('You cannot connect with yourself.'));
    }

    public static function tooMany(int $retryAfterSeconds): self
    {
        return new self('rate_limited', __('You have sent a lot of connection requests today. Try again later.'), $retryAfterSeconds);
    }

    public static function notOpen(): self
    {
        return new self('not_open', __('This request has already been answered.'));
    }

    public function participantMessage(): string
    {
        return $this->getMessage();
    }
}
