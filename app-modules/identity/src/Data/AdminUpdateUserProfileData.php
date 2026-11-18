<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The console's edit of an account's profile fields and settings (#800): the
 * ones the owner's own profile form validates (tagline, emoji, social links,
 * who may see the profile, the two opt-ins), read through the same rules so
 * the console cannot store what the owner's form would refuse, plus the two
 * typed preferences. Name, address, language and timezone stay on the
 * account form (`AdminUpdateUserData`); the username is the owner's to choose
 * (ADR-0065).
 */
#[TypeScript]
final class AdminUpdateUserProfileData extends Data
{
    public function __construct(
        public readonly ?string $tagline,
        public readonly ?string $statusEmoji,
        /** @var array<string, string>|null */
        public readonly ?array $socialLinks,
        public readonly string $visibility,
        public readonly bool $listedInAttendees = false,
        public readonly bool $showSeatPublicly = false,
        public readonly bool $emailNotifications = true,
        public readonly bool $consoleShortcuts = true,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $own = ProfileUpdateData::rules();
        $rules = [];

        foreach ($own as $key => $rule) {
            if (in_array($key, ['tagline', 'statusEmoji', 'visibility', 'listedInAttendees', 'showSeatPublicly'], true) || str_starts_with($key, 'socialLinks')) {
                $rules[$key] = $rule;
            }
        }

        return $rules + [
            'emailNotifications' => ['sometimes', 'boolean'],
            'consoleShortcuts' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return ProfileUpdateData::messages();
    }
}
