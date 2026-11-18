<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\User;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The account's own settings, read-only, on the console's account page (#800):
 * the typed preferences (`AccountPreferencesData`) and the locale and zone the
 * person chose. A null locale follows the brand's language (ADR-0068 section
 * 4), a null timezone follows the event's. The theme is a device setting the
 * browser keeps; the server stores none, so it cannot be shown here.
 */
#[TypeScript]
final class UserSettingsDetailData extends Data
{
    public function __construct(
        public readonly ?string $locale,
        public readonly ?string $timezone,
        public readonly bool $emailNotifications,
        public readonly bool $consoleShortcuts,
    ) {}

    public static function ofUser(User $user): self
    {
        return new self(
            $user->locale,
            $user->timezone,
            $user->preferences->emailNotifications,
            $user->preferences->consoleShortcuts,
        );
    }
}
