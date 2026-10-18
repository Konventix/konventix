<?php

declare(strict_types=1);

namespace Konventix\Messaging\Sending;

use Konventix\Messaging\Announcements\AnnouncementPayloadFactory;
use Konventix\Messaging\Data\SendMessageRequest;

/**
 * An announcement's test mail before publishing (#354, spec §3 decision 7):
 * one `messaging.announcement` mail per address, built by the same
 * `AnnouncementPayloadFactory` the wave's listener uses, under the same
 * topic (`content.announcements`, so the layout's footer carries the same
 * preferences link), so what the operator reads is the later mail.
 *
 * Address-only sends (`recipientId: null`): the brand's locale speaks,
 * because that is what a member who follows the brand gets (ADR-0068), and
 * with no recipient the topic resolves to mail alone with no preference
 * gate. `urgent`: no digest wait and no quota wait — still counted. The
 * rows carry `entry:<id>:test`, so the wave's own summary never counts them.
 *
 * It never publishes and never raises a domain event (the `SendTestMail`
 * precedent). Returns the number of mails `SendMessage` accepted — an
 * address it refused (suppression list, an address that can never receive
 * mail) is logged as such and not counted, so the console's "queued for N"
 * is true.
 */
final class SendAnnouncementTestMail
{
    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly AnnouncementPayloadFactory $payloads,
    ) {}

    /**
     * @param  list<string>  $addresses
     */
    public function handle(string $brandId, string $entryId, string $slug, string $title, ?string $body, array $addresses): int
    {
        $payload = $this->payloads->make($brandId, $slug, $title, $body);
        $accepted = 0;

        foreach ($addresses as $address) {
            $accepted += count($this->sendMessage->handle(new SendMessageRequest(
                recipientId: null,
                templateKey: 'messaging.announcement',
                payload: $payload,
                recipientEmail: $address,
                brandId: $brandId,
                topicKey: 'content.announcements',
                urgent: true,
                correlationKey: "entry:{$entryId}:test",
            )));
        }

        return $accepted;
    }
}
