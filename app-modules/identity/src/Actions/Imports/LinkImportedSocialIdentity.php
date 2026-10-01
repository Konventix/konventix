<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Imports;

use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Actions\LinkSocialIdentity;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Social\SocialIdentityAlreadyLinked;
use Konventix\Identity\Social\SocialIdentityData;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Models\Brand;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Attaches a Steam identity to an imported account, `linked_at` backdated.
 * Its only effects beyond the database are the synchronous events of
 * LinkSocialIdentity, so it is safe in a dry run as well.
 */
final class LinkImportedSocialIdentity implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    /**
     * @param  array<string, mixed>  $payload  providerUserId, nickname, avatarUrl, linkedAt
     */
    public function handle(Brand $brand, string $source, string $reference, array $payload): SocialIdentity
    {
        $id = app(ExternalReferences::class)->find($source, ImportAccount::ENTITY, $reference, (string) $brand->getKey());

        if ($id === null) {
            throw new NotFoundHttpException;
        }

        $valid = Validator::make($payload, [
            'providerUserId' => ['required', 'string', 'max:64'],
            'nickname' => ['nullable', 'string', 'max:255'],
            'avatarUrl' => ['nullable', 'string', 'max:2048'],
            'linkedAt' => ['nullable', 'date'],
        ])->validate();

        return DB::transaction(fn (): SocialIdentity => $this->attach(
            User::query()->findOrFail($id),
            $valid,
            now(),
        ));
    }

    /**
     * The shared body: link, then backdate. Used by ImportAccount for the
     * `steam` object of an item, which is why it takes the fallback time.
     *
     * @param  array<string, mixed>  $steam
     *
     * @throws ValidationException when the identity belongs to someone else or the account already has one
     */
    public function attach(User $user, array $steam, CarbonInterface $fallbackLinkedAt): SocialIdentity
    {
        try {
            $link = app(LinkSocialIdentity::class)->handle($user, new SocialIdentityData(
                provider: 'steam',
                providerUserId: (string) $steam['providerUserId'],
                nickname: $steam['nickname'] ?? null,
                avatarUrl: $steam['avatarUrl'] ?? null,
            ));
        } catch (SocialIdentityAlreadyLinked $e) {
            throw ValidationException::withMessages(['steam' => $e->getMessage()]);
        }

        if ($link->wasRecentlyCreated) {
            $link->forceFill(['linked_at' => isset($steam['linkedAt']) ? CarbonImmutable::parse($steam['linkedAt'])->utc() : $fallbackLinkedAt->utc()])->save();
        }

        return $link;
    }
}
