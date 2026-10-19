<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Concerns;

use Konventix\Identity\Enums\SocialAction;

/**
 * What an audit entry says about the three switches (#533, R8): only the
 * ones that changed, as `"<old>→<new>"` with `inherit`, `on`, `off`.
 */
trait AuditsSocialSwitches
{
    /**
     * @param  array<string, bool|null>  $before  keyed by `SocialAction` value
     * @param  array<string, bool|null>  $after  keyed by `SocialAction` value
     * @return array<string, string>
     */
    private function switchChanges(array $before, array $after): array
    {
        $changes = [];

        foreach (SocialAction::cases() as $action) {
            $old = $before[$action->value] ?? null;
            $new = $after[$action->value] ?? null;

            if ($old !== $new) {
                $changes[$action->value] = self::switchWord($old).'→'.self::switchWord($new);
            }
        }

        return $changes;
    }

    private static function switchWord(?bool $value): string
    {
        return match ($value) {
            null => 'inherit',
            true => 'on',
            false => 'off',
        };
    }
}
