<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\TemplateCatalog;

/**
 * Whether a session's server has run into its template's longest lease
 * (spec §6.6): renewal asks for at most `maxTTLSeconds` in total, so a lease
 * already that long cannot be extended and the desk should know before the
 * server goes. Asked of the brand's template list (the driver's ten-minute
 * cache); a list that is not there, or a template it does not name, means
 * "not known to be capped".
 */
final class ServerTimeLimit
{
    public function __construct(private readonly TemplateCatalog $templates) {}

    public function reached(MatchSession $session, ?Deployment $current): bool
    {
        $template = $session->getAttribute('mode_template');

        if (
            $current === null
            || ! is_string($template)
            || $current->provider !== DeploymentProvider::Spawnpoint
            || ! $current->state->holdsServer()
            || $current->allocated_at === null
            || $current->expires_at === null
        ) {
            return false;
        }

        $held = $current->expires_at->getTimestamp() - $current->allocated_at->getTimestamp();

        foreach ($this->templates->forBrand($session->brand_id) ?? [] as $option) {
            if ($option->name === $template && $option->maxTtlSeconds > 0) {
                return $held >= $option->maxTtlSeconds;
            }
        }

        return false;
    }
}
