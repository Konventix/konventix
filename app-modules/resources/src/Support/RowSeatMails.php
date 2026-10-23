<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Carbon\CarbonInterface;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Data\RowSeatReminderMailData;
use Konventix\Resources\Data\RowSeatUnpickedMailData;
use Konventix\Resources\Enums\RowReminderStage;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use PDOException;
use RuntimeException;

/**
 * The two mails Resources sends itself (#614, ADR-0048 point 3: the claims,
 * bindings and `resource_admissions` are this module's facts; Messaging
 * delivers): `resources.row-seat-reminder`, the morning seven days and one day
 * before the event, and `resources.row-seat-unpicked`, after a row moved to a
 * holder left without a counterpart seat (sent by #613's `MoveRowClaim`
 * through `sendUnpicked()`). Both are transactional — no topic, no opt-out:
 * they say where somebody's seat is or is not.
 *
 * A `SendMessage` refusal (no resolvable address) is caught and answered
 * `false`; any other failure propagates, so the sweep can hand its receipt back
 * and try again on the next tick. Links are absolute on the brand's own host
 * (`BrandUrl`), the way a mail has to carry them; a brand with no host yet gets
 * the mail without links.
 */
final class RowSeatMails
{
    public const string TEMPLATE_REMINDER = 'resources.row-seat-reminder';

    public const string TEMPLATE_UNPICKED = 'resources.row-seat-unpicked';

    /** @var array<string, string|null> */
    private array $bases = [];

    public function __construct(
        private readonly OperatorDateTimeFormat $dates,
        private readonly UserDirectory $directory,
    ) {}

    /**
     * Groups the mails of one claim's stage in the delivery log (the column
     * holds 64 characters, so the person is the row's own recipient, not part
     * of the key).
     */
    public static function reminderCorrelationKey(string $claimId, RowReminderStage $stage): string
    {
        return "row-seat-reminder:{$claimId}:{$stage->value}";
    }

    /**
     * @return bool whether the mail was handed to Messaging
     */
    public function sendReminder(ResourceClaim $claim, ResourceEventWindow $window, string $rowLabel, RowReminderRecipient $to, RowReminderStage $stage): bool
    {
        $base = $this->baseOf($claim->brand_id);
        $firstTicket = $to->firstTicketId();

        return $this->send(
            $claim->brand_id,
            $to->userId,
            self::TEMPLATE_REMINDER,
            new RowSeatReminderMailData(
                recipientName: $this->nameOf($to->userId),
                eventName: $this->eventName($window),
                eventStartsAt: $this->startText($window),
                rowLabel: $rowLabel,
                groupName: $claim->group_name,
                seatsToPick: count($to->ticketIds),
                notHandedOut: $to->notHandedOut,
                pickUrl: $base !== null && $firstTicket !== null
                    ? $base.route('resources.admission-seat.show', ['admission' => $firstTicket], false)
                    : null,
                ticketsUrl: $base !== null && $to->notHandedOut > 0
                    ? $base.route('registration.mine.show', ['registration' => $claim->registration_id], false)
                    : null,
            ),
            self::reminderCorrelationKey($claim->id, $stage),
        );
    }

    /**
     * The notice a holder gets when a row moved and their seat has no
     * counterpart in the new one (D-RES-12). Sent by `MoveRowClaim` (#613).
     *
     * @return bool whether the mail was handed to Messaging
     */
    public function sendUnpicked(ResourceClaim $claim, ResourceEventWindow $window, string $previousRowLabel, string $rowLabel, string $holderUserId, string $admissionId): bool
    {
        $base = $this->baseOf($claim->brand_id);

        return $this->send(
            $claim->brand_id,
            $holderUserId,
            self::TEMPLATE_UNPICKED,
            new RowSeatUnpickedMailData(
                recipientName: $this->nameOf($holderUserId),
                eventName: $this->eventName($window),
                eventStartsAt: $this->startText($window),
                previousRowLabel: $previousRowLabel,
                rowLabel: $rowLabel,
                pickUrl: $base === null ? null : $base.route('resources.admission-seat.show', ['admission' => $admissionId], false),
            ),
            "row-seat-unpicked:{$claim->id}",
        );
    }

    private function send(string $brandId, string $userId, string $templateKey, RowSeatReminderMailData|RowSeatUnpickedMailData $payload, string $correlationKey): bool
    {
        try {
            app(SendMessage::class)->handle(new SendMessageRequest(
                recipientId: $userId,
                templateKey: $templateKey,
                payload: $payload,
                brandId: $brandId,
                correlationKey: $correlationKey,
            ));
        } catch (RuntimeException $exception) {
            // A database error is a RuntimeException too (PDOException) and is
            // no refusal: let it through, the sweep hands its receipt back.
            if ($exception instanceof PDOException) {
                throw $exception;
            }

            // No resolvable address: the person cannot be written to. The
            // caller keeps its receipt — a courtesy is not retried into a loop.
            return false;
        }

        return true;
    }

    private function nameOf(string $userId): ?string
    {
        $name = $this->directory->namesFor([$userId])[$userId]['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function eventName(ResourceEventWindow $window): string
    {
        return $window->name ?? $window->slug ?? __('Event');
    }

    /**
     * The start on the event's own clock, the zone named: whoever reads it
     * reads the hour where the event is (ADR-0027, ADR-0088).
     */
    private function startText(ResourceEventWindow $window): string
    {
        /** @var CarbonInterface $start */
        $start = $window->starts_at;
        $zone = $window->timezone ?? 'UTC';

        return $this->dates->dateTime($start, $zone).' '.$start->copy()->setTimezone($zone)->format('T');
    }

    private function baseOf(string $brandId): ?string
    {
        if (! array_key_exists($brandId, $this->bases)) {
            $brand = Brand::query()->withoutGlobalScopes()->find($brandId);
            $this->bases[$brandId] = $brand === null ? null : app(BrandUrl::class)->baseFor($brand);
        }

        return $this->bases[$brandId];
    }
}
