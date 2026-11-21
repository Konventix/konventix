<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Resources\Support\PublicSeatplanReader;

/**
 * An event's published seat plans on a page of their own (#815), the target of
 * a match page's "where do the players sit" link. Public like the
 * `public-seatplan` block: the props are the block's (`PublicSeatplanReader`),
 * and the highlight is a list of handles the block matches against the names
 * the plan's own occupancy already carries (ADR-0089) — the server adds no
 * name, no seat and no person to what the block shows anywhere.
 *
 * `highlight` is a comma list of handles; anything that is not a handle
 * (Identity's format, `UsernameGenerator::FORMAT`, repeated here because
 * Resources may not import Identity, ADR-0004) is dropped, and at most twenty
 * are kept — a match has two sides. A listed event without a published plan,
 * an unlisted event and a made-up id all answer the same 404.
 */
final class EventSeatplanController
{
    /** A handle (ADR-0065), as Identity forms it. */
    private const string HANDLE = '/^(?!.*[._-]{2})[A-Za-z0-9](?:[A-Za-z0-9._-]{1,30}[A-Za-z0-9])$/';

    private const int MAX_HANDLES = 20;

    public function show(Request $request, string $event_ulid, PublicSeatplanReader $reader): Response
    {
        $plans = $reader->listedEventPlans($event_ulid);

        abort_if($plans === [], 404);

        // The guest page cache never stores a request with a query parameter
        // its route does not allow, so a highlighted page is never shared; the
        // plain page is the same for everybody anyway.
        return Inertia::render('seating/EventSeatplan', [
            'plans' => $plans,
            'highlightHandles' => $this->handles($request->string('highlight')->toString()),
        ]);
    }

    /**
     * @return list<string>
     */
    private function handles(string $raw): array
    {
        $handles = [];

        foreach (explode(',', $raw) as $candidate) {
            $candidate = trim($candidate);

            if ($candidate !== '' && preg_match(self::HANDLE, $candidate) === 1 && ! in_array($candidate, $handles, true)) {
                $handles[] = $candidate;
            }
        }

        return array_slice($handles, 0, self::MAX_HANDLES);
    }
}
