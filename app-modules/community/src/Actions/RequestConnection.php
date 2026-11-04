<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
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
 *
 * **Notice limit.** One "wants to connect" notice per pair and direction in
 * {@see self::NOTICE_WINDOW_SECONDS} (a `Cache::add` key), however often the
 * request is withdrawn and renewed.
 *
 * **Races.** A simultaneous A→B and B→A trips the pair's unique index for one of
 * them; that one runs once more and reaches the mutual-accept path.
 */
final class RequestConnection implements AuthorizesRows, AuthorizingAction
{
    use SendsConnectNotices;

    public const int MAX_PER_DAY = 30;

    public const int DECLINE_COOLDOWN_DAYS = 30;

    public const int NOTICE_WINDOW_SECONDS = 86400;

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
            $connection = $this->run($requesterId, $addresseeId, $brandId, $now, $limitKey);
        } catch (UniqueConstraintViolationException) {
            // Two requests for the same pair at once (A asks B while B asks A):
            // the other one stored the row. Run once more, so the row is found
            // and a mutual ask reaches its accept path.
            $connection = $this->run($requesterId, $addresseeId, $brandId, $now, $limitKey);
        }

        if ($connection->status === ConnectStatus::Pending && Cache::add(self::noticeKey($brandId, $requesterId, $addresseeId), true, self::NOTICE_WINDOW_SECONDS)) {
            $this->notifyConnect($addresseeId, $requesterId, $brandId, 'community.connect-requested', 'community.connect-request');
        }

        return $connection;
    }

    /**
     * The "wants to connect" notice is sent once per pair and direction in a
     * rolling {@see self::NOTICE_WINDOW_SECONDS}: withdrawing and asking again
     * moves the row back to `pending` but cannot ring the other person's bell
     * again (the simpler guard than a cooldown on withdrawn requests).
     */
    private static function noticeKey(string $brandId, string $requesterId, string $addresseeId): string
    {
        return 'community-connect-notice:'.$brandId.':'.$requesterId.':'.$addresseeId;
    }

    /**
     * @throws ConnectRefused
     * @throws UniqueConstraintViolationException when a simultaneous request stored the pair's row first
     */
    private function run(string $requesterId, string $addresseeId, string $brandId, CarbonImmutable $now, string $limitKey): ProfileConnection
    {
        return DB::transaction(function () use ($requesterId, $addresseeId, $brandId, $now, $limitKey): ProfileConnection {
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
                // The requester's own block: asking is a change of heart, but
                // not a way around the decline cooldown (`declined_at` survives
                // a block). Somebody else's block is final.
                ConnectStatus::Blocked => $existing->blocked_by_user_id === $requesterId && ! $this->coolingDown($existing, $requesterId, $now)
                    ? $this->store($existing, $requesterId, $addresseeId, $brandId, $now, $limitKey)
                    : throw ConnectRefused::unavailable(),
                ConnectStatus::Declined => $this->coolingDown($existing, $requesterId, $now)
                    ? throw ConnectRefused::unavailable()
                    : $this->store($existing, $requesterId, $addresseeId, $brandId, $now, $limitKey),
                ConnectStatus::Withdrawn => $this->store($existing, $requesterId, $addresseeId, $brandId, $now, $limitKey),
            };
        });
    }

    /**
     * Whether `$requesterId` is the person the row's last decline was for and
     * it happened less than {@see self::DECLINE_COOLDOWN_DAYS} days ago.
     */
    private function coolingDown(ProfileConnection $row, string $requesterId, CarbonImmutable $now): bool
    {
        return $row->requester_id === $requesterId
            && $row->declined_at?->greaterThan($now->subDays(self::DECLINE_COOLDOWN_DAYS)) === true;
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
            'declined_at' => null,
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
