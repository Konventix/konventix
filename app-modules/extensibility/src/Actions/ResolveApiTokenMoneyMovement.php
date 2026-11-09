<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Events\ApiTokenMoneyMovementResolved;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Extensibility\Money\ApiTokenMoneyLimit;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Settles a movement of a token's money ledger whose outcome nobody knew (#749).
 *
 * After an unclear result the ledger row stays `reserved` and holds the order
 * against the token (and counts against its limit) until the window passes.
 * A person looks at the payment provider's dashboard and says what happened:
 *
 * - **`paid`**: the money did move. The row becomes `confirmed`: it keeps
 *   counting against the limit and the same movement is still never asked of
 *   the provider again. Recording the refund on the order is a separate step.
 * - **`not_paid`**: nothing moved. The row becomes `released`: the room goes
 *   back and the token may try the movement again.
 *
 * **Only a person, never a token or an AI client**, for the same reason as
 * `SetApiTokenMoneyLimit`: a token must not be able to free its own limit or
 * unblock its own repeat of a refund. Only a `reserved` row can be settled; a
 * settled one is refused, so two people clicking cannot overwrite each other.
 * The row is read under the token's lock, the one `ApiTokenMoneyLimit::reserve()`
 * takes, so a settlement cannot interleave with a reservation.
 */
final class ResolveApiTokenMoneyMovement implements AuthorizesRows, AuthorizingAction
{
    public const string PAID = 'paid';

    public const string NOT_PAID = 'not_paid';

    public static function capability(): BackedEnum
    {
        return Permission::ManageApiTokens;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::User && app(ActingClient::class)->context() === null;
    }

    /**
     * @param  string  $outcome  `paid` or `not_paid`
     *
     * @throws InvalidArgumentException when the movement is not an unresolved one of this token
     */
    public function handle(ApiToken $token, string $movementId, string $outcome): ApiTokenMoneyMovement
    {
        if (! in_array($outcome, [self::PAID, self::NOT_PAID], true)) {
            throw new InvalidArgumentException('The outcome is paid or not_paid.');
        }

        return DB::transaction(function () use ($token, $movementId, $outcome): ApiTokenMoneyMovement {
            ApiToken::query()->whereKey($token->getKey())->lockForUpdate()->firstOrFail();

            $row = ApiTokenMoneyMovement::query()
                ->where('api_token_id', $token->getKey())
                ->whereKey($movementId)
                ->lockForUpdate()
                ->first();

            // Younger than the PSP clients' timeout it may still be in flight: not yet a matter for a person.
            if ($row === null
                || $row->status !== ApiTokenMoneyMovement::RESERVED
                || $row->created_at === null
                || $row->created_at->greaterThan(now()->subMinutes(ApiTokenMoneyLimit::SETTLE_AFTER_MINUTES))) {
                throw new InvalidArgumentException('This movement is not waiting for a decision.');
            }

            $row->forceFill($outcome === self::PAID
                ? ['status' => ApiTokenMoneyMovement::CONFIRMED, 'confirmed_at' => now()]
                : ['status' => ApiTokenMoneyMovement::RELEASED, 'released_at' => now()])->save();

            AfterCommit::dispatch(new ApiTokenMoneyMovementResolved(
                tokenId: (string) $token->getKey(),
                movementId: (string) $row->getKey(),
                outcome: $outcome,
                movementAction: $row->action,
                subjectKind: $row->subject_kind,
                subjectRef: $row->subject_ref,
                amountCents: $row->amount_cents,
                currency: $row->currency,
                brandId: $row->brand_id,
            ));

            return $row;
        });
    }
}
