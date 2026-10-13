<?php

declare(strict_types=1);

namespace Konventix\Platform\Storage;

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleShellCache;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The foreign origins the browser fetches media from on this request, for
 * the Content-Security-Policy's `img-src` / `media-src` (#399).
 *
 * A media link is built from a disk's public URL (ADR-0043): the deployment's
 * configured media disk, or — per brand — the bucket or CDN the brand brought
 * itself (`BrandStorageSetting::$url`, set at runtime in the storage
 * settings). So the answer depends on the brand and cannot be a deploy-time
 * constant: a brand host names its own brand's origin; the console names the
 * union for the brands the signed-in user may reach.
 *
 * Bound scoped (PlatformServiceProvider): it memoises per request and must
 * not carry one request's brands into the next an Octane worker serves.
 */
class MediaOrigins
{
    /** @var list<string>|null */
    private ?array $memo = null;

    public function __construct(
        private readonly BrandContext $brands,
        private readonly ConsoleScope $console,
        private readonly OperatorContext $operator,
    ) {}

    /**
     * Distinct `scheme://host[:port]` origins, the request's own included
     * only if the caller leaves it in (it is `'self'` anyway).
     *
     * @return list<string>
     */
    public function forRequest(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $mediaDisk = (string) config('filesystems.media_disk', 'media');

        $urls = [
            config('filesystems.disks.'.$mediaDisk.'.url'),
            config('filesystems.disks.media.url'),
            $this->bucketUrl($mediaDisk),
        ];

        $brandIds = $this->brandIds();

        foreach ($this->storageUrls($brandIds) as $url) {
            $urls[] = $url;
        }

        $origins = [];

        foreach ($urls as $url) {
            $origin = $this->originOf($url);

            if ($origin !== null) {
                $origins[$origin] = $origin;
            }
        }

        return $this->memo = array_values($origins);
    }

    /**
     * A public-direct S3 disk without a `url` still serves objects from the
     * bucket's own host, which is where Flysystem builds the links: the
     * endpoint itself for path-style addressing, `bucket.endpoint` otherwise
     * (AWS itself when there is no endpoint). Without this the images of a
     * deployment that forgot the URL would all be blocked.
     */
    private function bucketUrl(string $disk): ?string
    {
        $config = (array) config('filesystems.disks.'.$disk, []);
        $url = $config['url'] ?? null;

        if (($config['driver'] ?? null) !== 's3' || ! filter_var($config['public_direct'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || (is_string($url) && $url !== '')) {
            return null;
        }

        $bucket = $config['bucket'] ?? null;

        if (! is_string($bucket) || $bucket === '') {
            return null;
        }

        $endpoint = $config['endpoint'] ?? null;

        if (! is_string($endpoint) || $endpoint === '') {
            $region = is_string($config['region'] ?? null) && $config['region'] !== '' ? $config['region'] : 'us-east-1';

            return 'https://'.$bucket.'.s3.'.$region.'.amazonaws.com';
        }

        $parts = parse_url($endpoint);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $pathStyle = filter_var($config['use_path_style_endpoint'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $parts['scheme'].'://'.($pathStyle ? '' : $bucket.'.').$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * The brands' own bucket URLs. On a brand host — one brand, every
     * request — they are cached per brand in `BrandCache` (0.24.0 §4a) and a
     * storage-settings write bumps them; the console's brand list is read
     * directly.
     *
     * @param  list<string>  $brandIds
     * @return array<int, mixed>
     */
    private function storageUrls(array $brandIds): array
    {
        $read = fn (): array => BrandStorageSetting::withoutBrandScope()->whereIn('brand_id', $brandIds)->pluck('url')->all();

        return match (count($brandIds)) {
            0 => [],
            1 => app(BrandCache::class)->remember($brandIds[0], 'storage-urls', $read),
            default => $this->operator->id() === null
                ? $read()
                : app(ConsoleShellCache::class)->remember(
                    (string) $this->operator->id(),
                    'storage-urls:'.hash('xxh128', implode(',', $brandIds)),
                    $read,
                ),
        };
    }

    /** @return list<string> */
    private function brandIds(): array
    {
        if ($this->operator->hasOperator()) {
            return $this->console->brandIds();
        }

        $id = $this->brands->id();

        return $id === null ? [] : [$id];
    }

    private function originOf(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        // A CSP source expression takes no wildcard or quote from stored
        // data: only a plain host is let through.
        if (preg_match('/^[A-Za-z0-9.\-]+$/', $parts['host']) !== 1) {
            return null;
        }

        // A deployment without APP_URL leaves the local media disk on
        // http://localhost: outside local development that names the
        // visitor's own machine, never the deployment.
        if (! app()->isLocal() && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true)) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
