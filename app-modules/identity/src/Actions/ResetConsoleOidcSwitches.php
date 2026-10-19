<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\ConsoleOidcSetting;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Clears the console's overrides of "console sign-in enabled" and "SSO
 * only" (#534, spec §6.2), so the configuration decides again — the
 * documented way out of a broken identity provider when no break-glass
 * account is at hand. Every other console value stays. Dispatched by
 * `identity:console-sso:disable` as `identity:console-sso-cli`; audited
 * with the values it cleared.
 */
final class ResetConsoleOidcSwitches implements AuthorizingAction
{
    public const string ACTOR = 'identity:console-sso-cli';

    public function __construct(
        private readonly ConsoleOidcSettings $settings,
        private readonly AuditRecorder $audit,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageConsoleSso;
    }

    /**
     * @return array{enabled: bool, enforce: bool} what applies afterwards
     */
    public function handle(): array
    {
        $row = ConsoleOidcSetting::current();

        if ($row !== null && ($row->enabled !== null || $row->enforce !== null)) {
            $before = ['enabled_was' => $row->enabled, 'enforce_was' => $row->enforce];

            DB::transaction(fn () => $row->forceFill(['enabled' => null, 'enforce' => null])->save());

            $this->audit->record(action: 'identity.console-sso.switches-reset', context: $before);
        }

        $this->settings->forget();

        return ['enabled' => $this->settings->enabled(), 'enforce' => $this->settings->enforce()];
    }
}
