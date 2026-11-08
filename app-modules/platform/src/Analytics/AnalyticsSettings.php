<?php

declare(strict_types=1);

namespace Konventix\Platform\Analytics;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Konventix\Platform\Environment\DeploymentEnvironment;
use Konventix\Platform\Models\Brand;

/**
 * Whether, and for whom, Plausible analytics is on (#90, D-ANA-01, ADR-0101).
 *
 * Two switches and nothing else: the instance (this deployment has a
 * Plausible URL and the switch is on) and the brand (it stores its site's
 * script id). Off means off everywhere that asks: no tag, no relay routes,
 * no shared prop.
 *
 * The instance switch defaults to "this is a production instance", asked of
 * the same `DeploymentEnvironment` the environment ribbon (#68) uses, so a
 * development or staging instance stays silent even when it carries a
 * restored production database; `PLAUSIBLE_ENABLED` switches it either way
 * (staging for a test). Request-free and read from config on every call, so
 * a test can flip it with `config([...])`; safe as a singleton under Octane.
 */
final class AnalyticsSettings
{
    /**
     * The shape of a site-specific tracker's file name, as the dashboard
     * issues it (`/js/pa-<id>.js`). Strict on purpose: the id is put into a
     * URL on the operator's instance and must not be able to change its path.
     */
    public const SCRIPT_ID_PATTERN = '/^pa-[A-Za-z0-9_-]{8,60}$/';

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly DeploymentEnvironment $environment,
    ) {}

    public static function isValidScriptId(string $id): bool
    {
        return preg_match(self::SCRIPT_ID_PATTERN, $id) === 1;
    }

    /**
     * The instance's origin without a trailing slash, or null when none is
     * configured (or what is configured is not an http(s) origin).
     */
    public function instanceUrl(): ?string
    {
        $url = $this->config->get('services.plausible.url');

        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $parts = parse_url(trim($url));

        if ($parts === false || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** The instance switch: a URL, and "on" explicitly or by being production. */
    public function instanceOn(): bool
    {
        if ($this->instanceUrl() === null) {
            return false;
        }

        $enabled = $this->config->get('services.plausible.enabled');

        if ($enabled === null || $enabled === '') {
            return $this->environment->isProduction();
        }

        return filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The brand's script id when analytics runs for it, otherwise null: the
     * single question the tag, the relay and the shared prop all ask.
     */
    public function scriptIdFor(?Brand $brand): ?string
    {
        if ($brand === null || ! $this->instanceOn()) {
            return null;
        }

        $id = $brand->analytics_script_id;

        return is_string($id) && self::isValidScriptId($id) ? $id : null;
    }
}
