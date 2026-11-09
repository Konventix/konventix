<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\GameOps\Data\EventServersPageData;
use Konventix\GameOps\Data\PlayerMatchServerData;
use Konventix\GameOps\Data\PlayerServerData;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\EventSummary;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\EventMatchServersQuery;
use Konventix\GameOps\Queries\EventServersQuery;
use Konventix\GameOps\Queries\PlayableEventQuery;
use Konventix\GameOps\Status\ServerStatusStore;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Builds the player's server page of one event (#760, D-GOP-19). The single
 * place that decides who sees an address:
 *
 *  - the event must be one this brand has told GameOps about, published or
 *    running, or the page is a 404;
 *  - only a signed-in holder of a live ticket for that event (Platform's
 *    `TicketHolding`, which Admission answers from its own rows) gets any
 *    server, with the join password in the link; everybody else gets the
 *    event's name and the fact that the page needs a ticket, nothing more.
 *
 * Reads go through Queries; a row's secrets are read only here, only for
 * a holder, and only into `Servers\JoinLinks`.
 */
final class EventServersPage
{
    /** The page refreshes its status this often, in seconds. */
    public const int POLL_SECONDS = 15;

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly TicketHolding $tickets,
        private readonly ServerStatusStore $statuses,
    ) {}

    /**
     * @throws ModelNotFoundException when the event is no page of this brand
     */
    public function for(?Authenticatable $user, string $slug, string $feedUrl): EventServersPageData
    {
        $reader = $user === null ? $this->dispatcher->as(Actor::system('game-ops:public')) : $this->dispatcher;

        /** @var EventSummary $event */
        $event = $reader->query(PlayableEventQuery::class)->where('slug', $slug)->firstOrFail();
        $eventId = $event->event_id;
        $hasTicket = $user !== null && $this->tickets->holds((string) $user->getAuthIdentifier(), $eventId);

        $servers = [];
        $matchServers = [];

        if ($hasTicket) {
            $reader = $this->dispatcher;

            $staticRows = $reader->query(EventServersQuery::class, $eventId)->get();
            $deploymentRows = $reader->query(EventMatchServersQuery::class, $eventId)->get();

            // One cache read for the whole page, only for a holder: the page
            // never queries a server (#760).
            $keys = [];

            foreach ($staticRows as $row) {
                $keys[] = 'static:'.$row->getKey();
            }

            foreach ($deploymentRows as $row) {
                $keys[] = 'deployment:'.$row->getKey();
            }

            $statuses = $this->statuses->many($keys);

            foreach ($staticRows as $server) {
                /** @var StaticServer $server */
                $servers[] = new PlayerServerData(
                    id: (string) $server->getKey(),
                    name: $server->name,
                    kind: $server->kind,
                    join: JoinLinks::forStatic($server, revealPassword: true),
                    status: $statuses['static:'.$server->getKey()] ?? null,
                    clientVersion: $server->clientVersion(self::gameVersion($server))->specific(),
                );
            }

            $listed = array_map(static fn (PlayerServerData $server): string => $server->id, $servers);

            foreach ($deploymentRows as $deployment) {
                /** @var Deployment $deployment */
                // A catalogue server already listed keeps its own row.
                if ($deployment->static_server_id !== null && in_array($deployment->static_server_id, $listed, true)) {
                    continue;
                }

                $matchServers[] = new PlayerMatchServerData(
                    id: (string) $deployment->getKey(),
                    label: StaticServerUsage::label($deployment->getAttributes()['session_sides'] ?? null) ?? '',
                    tvUrl: JoinLinks::steam((string) $deployment->host, (int) $deployment->tv_port),
                    address: JoinLinks::address((string) $deployment->host, (int) $deployment->port),
                    status: $statuses['deployment:'.$deployment->getKey()] ?? null,
                    clientVersion: ClientVersion::ofGame(self::gameVersion($deployment))->specific(),
                );
            }
        }

        return new EventServersPageData(
            eventName: (string) $event->name,
            eventSlug: (string) $event->slug,
            signedIn: $user !== null,
            hasTicket: $hasTicket,
            servers: $servers,
            matchServers: $matchServers,
            feedUrl: $feedUrl,
            pollSeconds: $hasTicket ? self::POLL_SECONDS : null,
        );
    }

    /** The game's version setting the page's Queries joined onto a row. */
    private static function gameVersion(StaticServer|Deployment $row): ?string
    {
        $raw = $row->getAttributes()['game_client_version'] ?? null;

        return is_string($raw) ? $raw : null;
    }
}
