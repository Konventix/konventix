<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\Log;
use Konventix\Admission\Data\ClaimLinkMailData;
use Konventix\Admission\Events\ClaimLinkSent;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Tokens\ClaimLinkUrl;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use RuntimeException;

/**
 * Mails a bound claim link to the address it is bound to (#292 §4.1, #16
 * point 1). The recipient is an address, not an account: the person being
 * invited usually has none yet, which is the whole point of a claim link.
 *
 * Failure is logged and swallowed, the way `RegistrationMailer::send()`
 * does it: the link exists whether or not the mail went, and the manager
 * can still copy it out of the ticket manager. An unbound link (no
 * address) is never sent — there is nobody to send it to.
 *
 * The event name, the manager's handle and the banner all come from this
 * module's own read models (`admission_event_summaries`,
 * `admission_people`), never from Event or Identity (ADR-0004).
 *
 * ADR-0015 step 2 (addendum §3.2): `Capability::Authenticated`; the link
 * must belong to the admission, the admission's buyer must be the actor,
 * and the inviter named in the mail is the actor themselves.
 */
final class SendClaimLink implements AuthorizesRows, AuthorizingAction
{
    public const string TEMPLATE_KEY = 'admission.claim-link';

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly ClaimLinkUrl $links,
        private readonly OperatorDateTimeFormat $dates,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly MediaLibrary $media,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $link = $arguments[0] ?? $arguments['link'] ?? null;
        $admission = $arguments[1] ?? $arguments['admission'] ?? null;
        $inviterUserId = $arguments[2] ?? $arguments['inviterUserId'] ?? null;

        return $actor->type === ActorType::User
            && $link instanceof AdmissionClaimLink
            && $admission instanceof Admission
            && $link->admission_id === $admission->id
            && $admission->buyer_user_id === $actor->id
            && $inviterUserId === $actor->id;
    }

    public function handle(AdmissionClaimLink $link, Admission $admission, ?string $inviterUserId): bool
    {
        if ($link->intended_email === null) {
            return false;
        }

        $event = EventSummary::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('event_id', $admission->event_id)
            ->first();

        $bannerMediaId = $event?->ticketImageOrBannerMediaId();
        $banner = $bannerMediaId === null ? null : $this->media->referenceFor($bannerMediaId);

        try {
            $this->sendMessage->handle(new SendMessageRequest(
                recipientId: null,
                templateKey: self::TEMPLATE_KEY,
                payload: new ClaimLinkMailData(
                    eventName: $event?->name,
                    managerHandle: $inviterUserId === null ? null : self::handleFor(Person::query()->find($inviterUserId)?->username),
                    role: $admission->role,
                    claimUrl: $this->links->urlFor($link),
                    expiresAt: $this->dates->dateTime(
                        $link->expires_at,
                        $this->brandTimezone->handle($admission->brand_id),
                    ),
                ),
                recipientEmail: $link->intended_email,
                brandId: $admission->brand_id,
                heroImageUrl: $banner['url'] ?? null,
                heroImageAlt: $banner['altText'] ?? $event?->name,
            ));
        } catch (RuntimeException $exception) {
            Log::warning('Claim link mail could not be sent.', [
                'claim_link_id' => $link->id,
                'admission_id' => $admission->id,
                'reason' => $exception->getMessage(),
            ]);

            event(new ClaimLinkSent(linkId: $link->id, admissionId: $admission->id, brandId: $admission->brand_id, sent: false));

            return false;
        }

        event(new ClaimLinkSent(linkId: $link->id, admissionId: $admission->id, brandId: $admission->brand_id, sent: true));

        return true;
    }

    /**
     * The inviter as the mail shows them: the handle with its `@`, built
     * here because the template guard allows an echo of a payload field
     * and nothing more (ADR-0065, D-IDP-15); null when there is no handle,
     * which the template turns into a neutral wording.
     */
    private static function handleFor(?string $username): ?string
    {
        return $username === null || $username === '' ? null : '@'.$username;
    }
}
