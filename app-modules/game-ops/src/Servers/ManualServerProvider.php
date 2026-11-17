<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use LogicException;

/**
 * A server the desk attached (D-GOP-05, `AttachManualServer`): typed in, or
 * copied from the catalogue. GameOps holds it as a row: its address and its
 * encrypted secrets are on the deployment, there is no lease to read or
 * return, and releasing it is ending the row (`ReleaseDeployment`).
 */
class ManualServerProvider implements ServerProvider
{
    public function kind(): DeploymentProvider
    {
        return DeploymentProvider::Manual;
    }

    public function holdsLeases(): bool
    {
        return false;
    }

    public function request(MatchSession $session, Deployment $deployment): void
    {
        throw new LogicException('A server the desk attaches is not requested; AttachManualServer makes the deployment.');
    }

    public function acquire(MatchSession $session, Deployment $deployment): Lease
    {
        throw new LogicException('A server GameOps holds as a row has no lease to acquire.');
    }

    public function status(Deployment $deployment): ?Lease
    {
        throw new LogicException('A server GameOps holds as a row has no lease to read.');
    }

    public function server(Deployment $deployment): array
    {
        $secrets = $deployment->manual_secrets ?? [];

        if (($secrets['rcon_password'] ?? '') === '') {
            throw new ProviderMisconfigured('The manual server has no RCON password.');
        }

        return [
            new ServerEndpoint((string) $deployment->host, (int) $deployment->port, $deployment->tv_port),
            new ServerCredentials($secrets['rcon_password'], (string) ($secrets['server_password'] ?? '')),
        ];
    }

    public function release(Deployment $deployment): void
    {
        // Nothing to give back: the row ends in `ReleaseDeployment`.
    }
}
