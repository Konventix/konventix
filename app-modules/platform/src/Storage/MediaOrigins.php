<?php

declare(strict_types=1);

namespace Konventix\Platform\Storage;

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Operators\ConsoleScope;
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

        $urls = [
            config('filesystems.disks.'.config('filesystems.media_disk', 'media').'.url'),
            config('filesystems.disks.media.url'),
        ];

        $brandIds = $this->brandIds();

        if ($brandIds !== []) {
            foreach (BrandStorageSetting::withoutBrandScope()->whereIn('brand_id', $brandIds)->pluck('url') as $url) {
                $urls[] = $url;
            }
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

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
