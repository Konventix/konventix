<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Konventix\Community\Actions\Concerns\SendsConnectNotices;
use Konventix\Community\Connections\ContactEvent;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Community\Exceptions\ConnectRefused;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Brands\BrandContext;

/**
 * "Connect" on a profile (#655, D-BDG-04): the viewer asks, the connection
 * exists only once the other person accepts (`AcceptConnection`).
 *
 * **Who may ask.** A member of the brand who can see the other person's
 * profile under the existing visibility rules (`ProfileAccess`, ADR-0052):
 * `authorize()` runs the same gate the page ran, so an `internal` or `event`
 * profile cannot be asked by somebody who cannot open it, and the request
 * only ever happens between accounts of the one brand the page is on.
 *
 * **Refusals in `handle()`.** Yourself; an accepted or still pending
 * connection; a person who blocked you, and a person who declined you less
 * than {@see self::DECLINE_COOLDOWN_DAYS} days ago (both read as the same
 * `unavailable` sentence, so a block is not announced); and the rate limit.
 * If the other person already asked you, asking back is an answer: the
 * request is accepted at once.
 *
 * **Rate limit.** {@see self::MAX_PER_DAY} new requests per person and brand in
 * a rolling day, counted when a request is stored (an auto-accepted one and a
 * refused one cost nothing). It is the budget against spraying every badge
 * QR in a hall; the route adds a coarse per-minute throttle on top
 * (`community-connect`).
 */
final class RequestConnection implements AuthorizesRows, AuthorizingAction
{
    use SendsConnectNotices;

    public const int MAX_PER_DAY = 30;

    public const int DECLINE_COOLDOWN_DAYS = 30;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        [$requesterId, $addresseeId] = $arguments + [null, null];

        if ($actor->principal === null || $requesterId !== $actor->id || ! is_string($addresseeId)) {
            return false;
        }

        $access = app(ProfileAccess::class);

        return $access->viewerIsMember($actor->principal)
            && $access->resolveById($addresseeId, $actor->principal) !== null;
    }

    /**
     * @throws ConnectRefused
     */
    public function handle(string $requesterId, string $addresseeId): ProfileConnection
    {
        if ($requesterId === $addresseeId) {
            throw ConnectRefused::self();
        }

        $brandId = app(BrandContext::class)->id();

        if ($brandId === null) {
            throw new InvalidArgumentException('A connection request belongs to a brand; none is resolved.');
        }

        $now = CarbonImmutable::now()->utc();
        $limitKey = 'community-connect:'.$brandId.':'.$requesterId;

        try {
            $connection = DB::transaction(function () use ($requesterId, $addresseeId, $brandId, $now, $limitKey): ProfileConnection {
                $existing = ProfileConnection::withoutBrandScope()
                    ->forBrand($brandId)
                    ->between($requesterId, $addresseeId)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null) {
                    return $this->store(new ProfileConnection, $requesterId, $addresseeId, $brandId, $now, $limitKey);
                }

                return match ($existing->status) {
                    ConnectStatus::Accepted => throw ConnectRefused::alreadyConnected(),
                    ConnectStatus::Pending => $existing->requester_id === $requesterId
                        ? throw ConnectRefused::alreadyPending()
                        : $this->acceptMutual($existing, $brandId, $now),
                    ConnectStatus::Blocked => $existing->blocked_by_user_id === $requesterId
                        // The requester's own block: asking is a change of heart.
                        ? $this->store($existing, $requesterId, $addresseeId, $brandId, $now, $limitKey)
                        : throw ConnectRefused::unavailable(),
                    ConnectStatus::Declined => $existing->requester_id === $requesterId && $existing->responded_at?->greaterThan($now->subDays(self::DECLINE_COOLDOWN_DAYS)) === true
                        ? throw ConnectRefused::unavailable()
                        : $this->store($existing, $requesterId, $addresseeId, $brandId, $now, $limitKey),
                    ConnectStatus::Withdrawn => $this->store($existing, $requesterId, $addresseeId, $brandId, $now, $limitKey),
                };
            });
        } catch (UniqueConstraintViolationException) {
            // Two taps at once: the other one stored the row.
            throw ConnectRefused::alreadyPending();
        }

        if ($connection->status === ConnectStatus::Pending) {
            $this->notifyConnect($addresseeId, $requesterId, $brandId, 'community.connect-requested', 'community.connect-request');
        }

        return $connection;
    }

    private function store(ProfileConnection $row, string $requesterId, string $addresseeId, string $brandId, CarbonImmutable $now, string $limitKey): ProfileConnection
    {
        if (RateLimiter::tooManyAttempts($limitKey, self::MAX_PER_DAY)) {
            throw ConnectRefused::tooMany(RateLimiter::availableIn($limitKey));
        }

        $row->forceFill([
            'brand_id' => $brandId,
            'requester_id' => $requesterId,
            'addressee_id' => $addresseeId,
            'event_id' => null,
            'status' => ConnectStatus::Pending,
            'blocked_by_user_id' => null,
            'requested_at' => $now,
            'responded_at' => null,
        ])->save();

        RateLimiter::hit($limitKey, 86400);

        return $row;
    }

    private function acceptMutual(ProfileConnection $row, string $brandId, CarbonImmutable $now): ProfileConnection
    {
        $row->forceFill([
            'status' => ConnectStatus::Accepted,
            'event_id' => app(ContactEvent::class)->between($brandId, $row->requester_id, $row->addressee_id, $now),
            'responded_at' => $now,
        ])->save();

        // The first asker is told, as for any acceptance.
        $this->notifyConnect($row->requester_id, $row->addressee_id, $brandId, 'community.connect-accepted', 'community.connect-accepted');

        return $row;
    }
}
