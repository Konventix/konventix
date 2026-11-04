<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Community\Actions\Concerns\SendsConnectNotices;
use Konventix\Community\Connections\ContactEvent;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Community\Exceptions\ConnectRefused;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The addressee accepts a pending request (#655, D-BDG-04): from now on both
 * are in each other's contact list and see each other's social handles
 * (D-BDG-05). The contact's event is decided here and stored
 * (`ContactEvent`). The requester gets the in-app notice "X accepted".
 */
final class AcceptConnection implements AuthorizesRows, AuthorizingAction
{
    use SendsConnectNotices;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $connection = $arguments[0] ?? null;

        return $connection instanceof ProfileConnection && $connection->addressee_id === $actor->id;
    }

    /**
     * @throws ConnectRefused when the request is no longer open
     */
    public function handle(ProfileConnection $connection): ProfileConnection
    {
        $now = CarbonImmutable::now()->utc();

        DB::transaction(function () use ($connection, $now): void {
            $fresh = ProfileConnection::withoutBrandScope()->whereKey($connection->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ConnectStatus::Pending) {
                throw ConnectRefused::notOpen();
            }

            $fresh->forceFill([
                'status' => ConnectStatus::Accepted,
                'event_id' => app(ContactEvent::class)->between($fresh->brand_id, $fresh->requester_id, $fresh->addressee_id, $now),
                'responded_at' => $now,
            ])->save();

            $connection->setRawAttributes($fresh->getAttributes(), true);
        });

        $this->notifyConnect($connection->requester_id, $connection->addressee_id, $connection->brand_id, 'community.connect-accepted', 'community.connect-accepted');

        return $connection;
    }
}
