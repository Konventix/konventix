<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Resources\Support\PublicSeatplanReader;

/**
 * The two public, stateless answers behind the `public-seatplan` block
 * (D-RES-07): the plan and its occupancy, for anybody on the brand's host —
 * no session, no cookie, no account (the `lean` group, `routes/lean/`).
 *
 * Both are one cached JSON string each (`PublicSeatplanReader`); this class
 * only turns it into an HTTP answer. They are shareable by every viewer of
 * the brand, so they say `public` instead of the lean group's `no-store`
 * (the routes opt out of `NoStoreResponses`) and carry an ETag of the body,
 * so a returning browser's `If-None-Match` is a 304 without a body. The plan
 * may be two minutes old and the occupancy ten seconds; the server's own
 * freshness is five minutes and three seconds.
 *
 * A plan that is not published, an event that is not listed, another brand's
 * ids and made-up ids all answer the same 404: a stranger learns nothing
 * about which exist. 404 is `no-cache, private` by Symfony's default, so
 * nobody caches a refusal that a publish would turn into an answer.
 */
final class PublicSeatplanController
{
    private const string PLAN_CACHE = 'public, max-age=120';

    private const string OCCUPANCY_CACHE = 'public, max-age=10';

    public function plan(Request $request, string $event, string $plan, PublicSeatplanReader $reader): Response
    {
        return $this->answer($request, $reader->planBody($event, $plan), self::PLAN_CACHE);
    }

    public function occupancy(Request $request, string $event, string $plan, PublicSeatplanReader $reader): Response
    {
        return $this->answer($request, $reader->occupancyBody($event, $plan), self::OCCUPANCY_CACHE);
    }

    /**
     * @param  array{etag: string, body: string}|null  $entry
     */
    private function answer(Request $request, ?array $entry, string $cacheControl): Response
    {
        abort_if($entry === null, 404);

        $response = response($entry['body'], 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => $cacheControl,
            'ETag' => '"'.$entry['etag'].'"',
        ]);

        $response->isNotModified($request);

        return $response;
    }
}
