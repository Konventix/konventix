<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Community\Exceptions\ConnectRefused;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Ignores a person (#655): whatever the pair's state, it becomes `blocked`.
 * The person can no longer ask the blocker to connect, and a connection that
 * existed ends (handles hidden again). They are not told; their further
 * requests read as "not possible right now" (`ConnectRefused::unavailable()`).
 * The blocker lifts it by asking the person themselves. A block by the other
 * person is never taken over: blocking a row the other side blocked does nothing.
 *
 * Works without a prior request, for the QR-scanning stranger who has not
 * asked yet: the row then names the other person as requester.
 */
final class BlockConnection implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        [$blockerId, $otherUserId, $brandId] = $arguments + [null, null, null];

        // The other person must be a member of the brand: a block is not a way
        // to write rows about arbitrary ids.
        return $blockerId === $actor->id
            && is_string($otherUserId)
            && is_string($brandId)
            && CommunityMember::withoutBrandScope()->forBrand($brandId)->where('user_id', $otherUserId)->exists();
    }

    /**
     * @throws ConnectRefused when blocking oneself
     */
    public function handle(string $blockerId, string $otherUserId, string $brandId): ProfileConnection
    {
        if ($blockerId === $otherUserId) {
            throw ConnectRefused::self();
        }

        if ($brandId === '') {
            throw new InvalidArgumentException('A block belongs to a brand.');
        }

        $now = CarbonImmutable::now()->utc();

        // A request inserted at the same moment trips the pair's unique index;
        // the second run finds that row and updates it.
        try {
            return $this->block($blockerId, $otherUserId, $brandId, $now);
        } catch (UniqueConstraintViolationException) {
            return $this->block($blockerId, $otherUserId, $brandId, $now);
        }
    }

    private function block(string $blockerId, string $otherUserId, string $brandId, CarbonImmutable $now): ProfileConnection
    {
        return DB::transaction(function () use ($blockerId, $otherUserId, $brandId, $now): ProfileConnection {
            $row = ProfileConnection::withoutBrandScope()
                ->forBrand($brandId)
                ->between($blockerId, $otherUserId)
                ->lockForUpdate()
                ->first() ?? new ProfileConnection;

            // Already blocked by the other person: that block stays theirs. The
            // second block is a quiet no-op, so a blocked person can neither
            // take the block over nor learn that it exists.
            if ($row->exists && $row->status === ConnectStatus::Blocked && $row->blocked_by_user_id !== $blockerId) {
                return $row;
            }

            if (! $row->exists) {
                $row->forceFill([
                    'brand_id' => $brandId,
                    'requester_id' => $otherUserId,
                    'addressee_id' => $blockerId,
                    'requested_at' => $now,
                ]);
            }

            // `declined_at` is left alone: the decline cooldown outlives a block.
            $row->forceFill([
                'status' => ConnectStatus::Blocked,
                'blocked_by_user_id' => $blockerId,
                'event_id' => null,
                'responded_at' => $now,
            ])->save();

            return $row;
        });
    }
}
