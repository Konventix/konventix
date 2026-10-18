<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Hub;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Sponsoring\Data\SponsorsCardData;
use Konventix\Sponsoring\Support\PublicSponsors;
use Konventix\Sponsoring\Support\VisibleSponsors;

/**
 * The live hub's Sponsors card (event sponsors design §5, D-SPO-06): the
 * running event's visible sponsors (D-SPO-04) in its order. Null when there
 * are none, which withdraws the card (Platform `HubCard`).
 */
final class SponsorsCard
{
    public function __construct(
        private readonly VisibleSponsors $visible,
        private readonly PublicSponsors $public,
    ) {}

    public function __invoke(ActiveEventData $event, Authenticatable $user): ?SponsorsCardData
    {
        $sponsors = $this->public->of($this->visible->forEvent($event->eventId, now()));

        return $sponsors === [] ? null : new SponsorsCardData($sponsors);
    }
}
