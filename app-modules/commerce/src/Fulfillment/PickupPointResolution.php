<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

/**
 * What an event's pickup point is right now (D-COM-25, ADR-0087): exactly
 * one offered station of type `pickup` resolves it; none, or more than one,
 * leaves the event without a pickup point — `pickup_at_event` goods cannot be
 * bought until the organiser has exactly one, and the console says which
 * stations compete.
 */
final readonly class PickupPointResolution
{
    /**
     * @param  list<array{stationId: string, name: string}>  $candidates  every offered pickup station of the event, by name
     */
    public function __construct(public array $candidates) {}

    public static function none(): self
    {
        return new self([]);
    }

    public function isResolved(): bool
    {
        return count($this->candidates) === 1;
    }

    public function isMissing(): bool
    {
        return $this->candidates === [];
    }

    public function isAmbiguous(): bool
    {
        return count($this->candidates) > 1;
    }

    /** The station id of the one pickup point, null while unresolved. */
    public function stationId(): ?string
    {
        return $this->isResolved() ? $this->candidates[0]['stationId'] : null;
    }

    /** The name of the one pickup point, null while unresolved. */
    public function name(): ?string
    {
        return $this->isResolved() ? $this->candidates[0]['name'] : null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_column($this->candidates, 'name');
    }
}
