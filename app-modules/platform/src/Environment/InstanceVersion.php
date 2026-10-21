<?php

declare(strict_types=1);

namespace Konventix\Platform\Environment;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Konventix\Platform\Data\InstanceVersionData;
use Throwable;

/**
 * Which build this instance is, answered once for everything that has to name
 * it (D-PLT-16, D-PLT-17): the console, the ribbon, the footer, a support
 * report, the metrics, the log context and the cache keys.
 *
 * Three facts, all baked or injected at deploy time and none of them worked
 * out inside the container (there is no git checkout in a built image):
 * `app.version` — the SemVer the Helm chart sets, `dev` when nothing did —
 * and `app.commit` and `app.build_date`, which the image build bakes in
 * (`APP_COMMIT`, `APP_BUILD_DATE`). Helm stays the source of the SemVer; this
 * class only reads it.
 *
 * **Two audiences, two forms.** `full()` is the exact value and goes only
 * where the reader is the operator or the machine: the console, a support
 * report, `konventix_build_info`, the log context and — load-bearing — the
 * cache keys, which must differ between two patch releases because a cached
 * value's shape may differ between the pods of a rolling deploy. `public()`
 * is what every other viewer may see: Major.Minor, identical for everyone and
 * therefore cacheable, and no help to someone matching a build against a list
 * of known vulnerabilities.
 *
 * Config-derived and request-free, so it is bound as a singleton; it reads
 * the config on every call rather than caching it, so a test may switch the
 * version with `config([...])` and see the answer change.
 */
final class InstanceVersion
{
    /** What `config/app.php` falls back to, and what a non-SemVer value is shown as. */
    public const DEV = 'dev';

    /**
     * Long enough to be unique in a repository this size, short enough for a
     * sidebar; the same length GitLab's `$CI_COMMIT_SHORT_SHA` uses.
     */
    public const SHORT_COMMIT_LENGTH = 8;

    /**
     * SemVer 2.0.0 (optional `v`, optional patch, pre-release and build
     * metadata allowed). The patch is optional so that a chart that only ever
     * writes `0.34` is still read as a version rather than as `dev`.
     */
    private const SEMVER = '/^v?(?<major>0|[1-9]\d*)\.(?<minor>0|[1-9]\d*)(?:\.(?:0|[1-9]\d*))?(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/';

    public function __construct(private readonly ConfigRepository $config) {}

    /**
     * The version as configured, or `dev` when none is. This is the value the
     * cache keys carry — never shorten it, and never show it publicly.
     */
    public function full(): string
    {
        $version = $this->config->get('app.version');

        return is_string($version) && $version !== '' ? $version : self::DEV;
    }

    /**
     * What a viewer who is not a console user may see: `Major.Minor` of a
     * SemVer (`0.34.2`, `v0.34.2` and `0.34.0-rc.1` all read `0.34`).
     *
     * Anything that is not a SemVer — `dev`, a commit hash (what the image
     * carries when it runs without the chart), a branch or a date — reads
     * `dev`. A hash would identify the build exactly, which is what this form
     * exists to avoid, so there is no "shortened" variant of it.
     */
    public function public(): string
    {
        if (preg_match(self::SEMVER, trim($this->full()), $parts) !== 1) {
            return self::DEV;
        }

        return $parts['major'].'.'.$parts['minor'];
    }

    /**
     * The commit the image was built from, or null when the build did not
     * pass one (a local run, an image built before this was baked in).
     */
    public function commit(): ?string
    {
        $commit = $this->config->get('app.commit');

        if (! is_string($commit) || trim($commit) === '') {
            return null;
        }

        return trim($commit);
    }

    public function shortCommit(): ?string
    {
        $commit = $this->commit();

        return $commit === null ? null : substr($commit, 0, self::SHORT_COMMIT_LENGTH);
    }

    /**
     * When the image was built, in UTC; null when the build did not say or
     * the value is not a date.
     */
    public function buildDate(): ?CarbonImmutable
    {
        $date = $this->config->get('app.build_date');

        if (! is_string($date) || trim($date) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($date))->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Everything the console shows, in one value. Never share this with a
     * brand-facing page.
     */
    public function details(): InstanceVersionData
    {
        return new InstanceVersionData(
            version: $this->full(),
            commit: $this->commit(),
            shortCommit: $this->shortCommit(),
            builtAt: $this->buildDate()?->toIso8601ZuluString(),
        );
    }
}
