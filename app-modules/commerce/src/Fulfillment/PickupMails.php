<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Data\PickupCodeMailData;
use Konventix\Commerce\Data\PickupLineData;
use Konventix\Commerce\Data\PickupReminderMailData;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Settlement\PayerUrls;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Data\AttachmentData;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\MessageAlreadyLogged;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * The two mails of a pickup order that carry its code (F5c, D-COM-22,
 * D-COM-32): `commerce.pickup-code` the moment the order is paid, and
 * `commerce.pickup-reminder` the morning before the event. Both are
 * transactional (no topic, no opt-out — they carry what the guest needs to
 * collect what they paid for), both attach the code's QR as
 * `pickup-code.png` (embedded in the body, the typed code beside it) and
 * render the one passage every pickup mail shares
 * (`Mail\CommerceMessageTemplates::FULFILLMENT_MAIL_*`: the point or address, the
 * forfeit note, the code, the photo-ID line).
 *
 * The recipient is the order's payer (ADR-0044); an order without one, or
 * without a code, is logged and skipped. A `SendMessage` refusal (no
 * resolvable address) is caught as `SendOrderConfirmationOnOrderPlaced`
 * catches it: the order stands and the page still shows the code. Both
 * answer whether a mail was handed to Messaging.
 *
 * The code mail is guarded by its correlation key (`MessageAlreadyLogged`),
 * so a queue retry, or the `OrderPaid` of a repaid order, never sends it
 * twice. The reminder's guard is the order's own stamp, set by
 * `RemindPickupOrders` under the order's row lock before this runs.
 */
final class PickupMails
{
    public const string TEMPLATE_CODE = 'commerce.pickup-code';

    public const string TEMPLATE_REMINDER = 'commerce.pickup-reminder';

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly PayerUrls $urls,
        private readonly DescribeFulfillment $fulfillment,
        private readonly PickupCodeImage $images,
        private readonly OperatorDateTimeFormat $dates,
        private readonly MessageAlreadyLogged $alreadyLogged,
    ) {}

    /**
     * The mail a paid pickup order's payer gets with the code.
     */
    public function sendCode(Order $order): bool
    {
        $correlationKey = self::codeCorrelationKey($order);

        if ($this->alreadyLogged->handle((string) $order->brand_id, $correlationKey, self::TEMPLATE_CODE)) {
            return false;
        }

        $parts = $this->partsFor($order);

        if ($parts === null) {
            return false;
        }

        $lines = array_values(OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('settles_kind', 'product')
            ->orderBy('position')
            ->get()
            ->map(static fn (OrderLine $line): array => ['label' => $line->label, 'quantity' => $line->quantity])
            ->all());

        return $this->send($order, self::TEMPLATE_CODE, new PickupCodeMailData(
            orderNumberShort: SettlementInstructions::orderReference($order),
            recipientName: $order->billing_party?->displayName(),
            fulfillmentType: $parts['fulfillmentType'],
            pickupPointName: $parts['pickupPointName'],
            pickupAddress: $parts['pickupAddress'],
            pickupCode: $parts['pickupCode'],
            minimumAge: $parts['minimumAge'],
            lines: $lines,
            eventName: $parts['eventName'],
            eventStartsAt: $parts['eventStartsAt'],
            orderUrl: $this->urls->order($order),
            ordersUrl: $this->urls->orders((string) $order->brand_id),
            qrContentId: PickupCodeImage::CONTENT_ID,
        ), $correlationKey);
    }

    /**
     * The reminder of the morning before the event, naming what is still to
     * collect.
     *
     * @param  list<PickupLineData>  $openLines  the lines with units left; the age line is asked of these only
     */
    public function sendReminder(Order $order, array $openLines): bool
    {
        $parts = $this->partsFor($order);

        if ($parts === null) {
            return false;
        }

        return $this->send($order, self::TEMPLATE_REMINDER, new PickupReminderMailData(
            orderNumberShort: SettlementInstructions::orderReference($order),
            recipientName: $order->billing_party?->displayName(),
            fulfillmentType: $parts['fulfillmentType'],
            pickupPointName: $parts['pickupPointName'],
            pickupAddress: $parts['pickupAddress'],
            pickupCode: $parts['pickupCode'],
            minimumAge: PickupStanding::highestAge($openLines),
            openLines: array_map(
                static fn (PickupLineData $line): array => ['label' => $line->label, 'quantity' => $line->leftQuantity],
                $openLines,
            ),
            eventName: $parts['eventName'],
            eventStartsAt: $parts['eventStartsAt'],
            orderUrl: $this->urls->order($order),
            ordersUrl: $this->urls->orders((string) $order->brand_id),
            qrContentId: PickupCodeImage::CONTENT_ID,
        ), "order:{$order->getKey()}:pickup-reminder");
    }

    public static function codeCorrelationKey(Order $order): string
    {
        return "order:{$order->getKey()}:pickup-code";
    }

    /**
     * What both mails say about the order's pickup, or null when there is
     * nobody to tell or nothing to say.
     *
     * @return array{fulfillmentType: string, pickupPointName: ?string, pickupAddress: ?string, pickupCode: string, minimumAge: ?int, eventName: ?string, eventStartsAt: ?string}|null
     */
    private function partsFor(Order $order): ?array
    {
        if ($order->payer_user_id === null) {
            Log::warning('Pickup order with no payer; no pickup mail.', [
                'order_id' => $order->getKey(),
                'brand_id' => $order->brand_id,
            ]);

            return null;
        }

        $fields = $this->fulfillment->mailFieldsFor($order);

        if ($fields['pickupCode'] === null) {
            Log::warning('Pickup order without a pickup code; no pickup mail.', [
                'order_id' => $order->getKey(),
                'brand_id' => $order->brand_id,
            ]);

            return null;
        }

        $schedule = $order->event_id === null
            ? null
            : EventSchedule::withoutBrandScope()
                ->where('brand_id', $order->brand_id)
                ->where('event_id', $order->event_id)
                ->first();

        return [
            ...$fields,
            'pickupCode' => $fields['pickupCode'],
            'eventName' => $schedule?->name,
            'eventStartsAt' => $this->startText($schedule),
        ];
    }

    /**
     * The start on the event's own clock, the zone named — the guest reads the
     * hour where the event is.
     */
    private function startText(?EventSchedule $schedule): ?string
    {
        $start = $schedule?->startsAtInstant();

        if ($schedule === null || $start === null) {
            return null;
        }

        $zone = (string) $schedule->timezone;

        return $this->dates->dateTime($start, $zone).' '.$start->setTimezone($zone)->format('T');
    }

    private function send(Order $order, string $templateKey, PickupCodeMailData|PickupReminderMailData $payload, string $correlationKey): bool
    {
        try {
            $this->sendMessage->handle(new SendMessageRequest(
                recipientId: (string) $order->payer_user_id,
                templateKey: $templateKey,
                payload: $payload,
                brandId: (string) $order->brand_id,
                attachments: new DataCollection(AttachmentData::class, [
                    // Embedded in the body (`cid:`), base64 so the delivery log's
                    // JSON column can keep it: Gmail and Outlook render a PNG.
                    new AttachmentData(
                        as: PickupCodeImage::ATTACHMENT,
                        content: base64_encode($this->images->png((string) $order->pickup_code)),
                        mime: 'image/png',
                        contentId: PickupCodeImage::CONTENT_ID,
                        base64: true,
                    ),
                ]),
                correlationKey: $correlationKey,
            ));
        } catch (RuntimeException $exception) {
            Log::warning('Pickup mail could not be sent.', [
                'order_id' => $order->getKey(),
                'template' => $templateKey,
                'reason' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }
}
