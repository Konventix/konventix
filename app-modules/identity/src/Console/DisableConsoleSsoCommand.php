<?php

declare(strict_types=1);

namespace Konventix\Identity\Console;

use Illuminate\Console\Command;
use Konventix\Identity\Actions\ResetConsoleOidcSwitches;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * `identity:console-sso:disable` (#534): the way back into a console whose
 * identity provider is broken while "SSO only" is on and no break-glass
 * account is available. Clears the console's switches; when the
 * configuration itself enforces, it says which Helm value to change.
 */
final class DisableConsoleSsoCommand extends Command
{
    protected $signature = 'identity:console-sso:disable';

    protected $description = 'Clear the console overrides of console sign-in and SSO only, so the configuration decides again';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var array{enabled: bool, enforce: bool} $now */
        $now = $dispatcher->as(Actor::system(ResetConsoleOidcSwitches::ACTOR))
            ->dispatch(ResetConsoleOidcSwitches::class);

        $this->components->info(sprintf(
            'Console overrides cleared. The configuration now decides: sign-in through OIDC %s, SSO only %s.',
            $now['enabled'] ? 'on' : 'off',
            $now['enforce'] ? 'on' : 'off',
        ));

        if ($now['enabled'] && $now['enforce']) {
            $this->components->warn('The configuration itself enforces SSO only (CONSOLE_OIDC_ENFORCE). Set the Helm value consoleOidc.enforce to false and redeploy to open password sign-in.');
        }

        return self::SUCCESS;
    }
}
