<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Event\Publishing\LanPartyDocument;
use Konventix\Event\Publishing\LppsSwitch;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;

/**
 * `GET /.well-known/lan-party.json` on a brand's host (D-PUB-01, D-PUB-02,
 * ADR-0100, #757): the LAN Party Publishing Standard v2 document, for LAN
 * directories to find the brand's events by themselves.
 *
 * Stateless (the `lean` group: no session, no cookie) and the same for every
 * visitor, so it says `public, max-age=300` instead of the group's `no-store`
 * (the route opts out of `NoStoreResponses`), is open to any origin, and
 * carries an ETag of the body. The body is built at most every five minutes
 * per brand (`BrandCache`, a short TTL instead of invalidating on every
 * write; saving LAN details or the brand's settings moves it earlier).
 *
 * A brand that has not switched LPPS on answers a plain 404 (404 is
 * `no-cache, private` by Symfony's default), as does a host that is no brand.
 */
final class LanPartyDocumentController
{
    private const string CACHE_CONTROL = 'public, max-age=300';

    public function __invoke(Request $request, BrandContext $brands, LppsSwitch $switch, LanPartyDocument $document, BrandCache $cache): Response
    {
        $brand = $brands->current();
        abort_if($brand === null || ! $switch->enabled((string) $brand->getKey()), 404);

        /** @var array{etag: string, body: string} $entry */
        $entry = $cache->rememberIn((string) $brand->getKey(), 'lpps', 'document', function () use ($document, $brand): array {
            $body = json_encode($document->build($brand), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return ['etag' => md5($body), 'body' => $body];
        }, 300);

        $response = response($entry['body'], 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => self::CACHE_CONTROL,
            'Access-Control-Allow-Origin' => '*',
            'ETag' => '"'.$entry['etag'].'"',
        ]);

        $response->isNotModified($request);

        return $response;
    }
}
