<?php

declare(strict_types=1);

namespace Konventix\Platform\Fulfillment;

/**
 * Handing over pre-ordered goods from a device that is not Commerce's own
 * screen (ADR-0087 point 6, D-COM-22): Admission's entrance app looks an
 * order up by its pickup code and hands units of it over, without reading a
 * Commerce table and without Commerce knowing the entrance app. In
 * `TicketHolding`'s shape: a Platform class over one tagged binding
 * (Commerce's), and with none bound it fails closed — nothing is found and
 * every handover is refused as `unavailable`.
 *
 * **Online only** (D-COM-33): every answer is the owner's state at the moment
 * of the call, and nothing here is memoised. The caller vouches for who is
 * asking (`HandoverActor`): Admission only calls it from its authenticated
 * entrance route, for a device whose checkpoint is a pickup point.
 *
 * Bound `scoped()` like the audience contracts; payloads are scalars and this
 * namespace's Data classes (ADR-0004).
 */
final class PickupHandover
{
    public const string TAG = 'konventix.pickup-handover';

    /**
     * @param  iterable<PickupHandoverProvider>  $providers
     */
    public function __construct(private readonly iterable $providers) {}

    /**
     * Whether anything answers at all — false when no module bound the
     * contract, so the caller can say "not available here" instead of
     * "unknown code".
     */
    public function available(): bool
    {
        return $this->provider() !== null;
    }

    /**
     * The paid pickup order behind the code at this brand and event, with
     * what is left of each line; null for an unknown code, a code of another
     * event or brand, an order that is not paid, and when nothing is bound.
     */
    public function lookup(string $brandId, string $eventId, string $code): ?PickupHandoverViewData
    {
        return $this->provider()?->lookup($brandId, $eventId, $code);
    }

    /**
     * Hands over `$quantities` (order line id => units now) of the order
     * behind the code. `$ageConfirmed` is the person handing over confirming
     * the collector's age (D-COM-33). `$expectedHandedOver` (order line id =>
     * units already handed over, as the caller last saw the line) makes a
     * repeated request safe: when a line moved since, nothing is written and
     * the refusal is `changed`, with the order as it now stands. Refusals are
     * results, never exceptions.
     *
     * @param  array<string, int>  $quantities
     * @param  array<string, int>|null  $expectedHandedOver
     */
    public function handOver(
        string $brandId,
        string $eventId,
        string $code,
        array $quantities,
        bool $ageConfirmed,
        HandoverActor $actor,
        ?array $expectedHandedOver = null,
    ): PickupHandoverResultData {
        $provider = $this->provider();

        if ($provider === null) {
            return PickupHandoverResultData::refused(
                PickupHandoverRefusal::Unavailable,
                __('Pre-ordered goods cannot be handed over here.'),
            );
        }

        return $provider->handOver($brandId, $eventId, $code, $quantities, $ageConfirmed, $actor, $expectedHandedOver);
    }

    /** The one binding, in tag order; null when none is tagged. */
    private function provider(): ?PickupHandoverProvider
    {
        foreach ($this->providers as $provider) {
            return $provider;
        }

        return null;
    }
}
