<?php

declare(strict_types=1);

namespace Konventix\Commerce\Notices;

use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Data\OperationsNoticeData;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Enums\Permission;
use Konventix\Messaging\Notices\DefaultNoticeStage;
use Konventix\Messaging\Notices\NoticeRequest;
use Konventix\Messaging\Notices\RaisedNotice;
use Konventix\Messaging\Notices\RaiseNotice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Spatie\LaravelData\Data;
use Throwable;

/**
 * The one way Commerce tells the orga about something (D-NTF-02, D-NTF-09,
 * ADR-0095, #649 AP5). Every `OperationsNoticeKind` is a notice type on
 * Messaging's chains; a call site names the kind, the subject and the scope
 * that makes repeats one notice, and Messaging decides who hears about it and
 * when. Before 0.37.0 nine call sites looped over every holder of
 * `commerce.manage-products` and paged each one, which was 119 urgent mails in
 * three weeks on one production instance; a loop over role holders in
 * Commerce is now a defect (`CommerceNoticeChainsTest` guards it).
 *
 * **The dedupe key** is `<kind>:<scope>`, unique within the type and never
 * reused (`NoticeRequest::$dedupeKey`, D-ESC-10). Each call site documents its
 * scope; the rule is "what makes a second report the same news":
 *
 * | kind | subject | scope |
 * |---|---|---|
 * | `stock-exhausted` | variant | `{variantId}:{brand-local date}` |
 * | `payment-failed` | order | `{orderId}` — a second failed attempt on the same order does not page again |
 * | `payment-reconciled` | payment | `{paymentId}:{what was corrected}` |
 * | `payment-reversed`, `dispute-opened` | payment | `{reversalId}` |
 * | `payment-unapplied` | payment | `{paymentId}` |
 * | `unit-refund-failed` | order | `{reductionId}` |
 * | `sweep-cancelled-unsettled` | order | `{orderId}` |
 * | `legacy-payment-reversal` | payment | `{paymentId}:{provider reference}:{status}` |
 * | `deferred-order-placed` | order | `{orderId}` |
 * | `checkout-abandoned` | order | `{orderId}` |
 *
 * **Never fails the caller.** A notice is news about money that already
 * moved or a sweep that already ran: a refused or broken raise is logged and
 * swallowed, the way the old loops swallowed a failed send. `RaiseNotice`
 * itself never fails on a failed stage-1 send (the tick retries it), so what
 * reaches the catch here is a programming error — an unregistered type, an
 * unresolvable operator — which the log names.
 *
 * Dispatched as `commerce:operations-notice` (`RaiseNotice` is system-only):
 * the listeners, the reconciliation command and the sweeps all raise through
 * here, so none of them runs the Action with `->handle()`.
 */
final class OperationsNotices
{
    /**
     * ADR-0048 point 3: Commerce's topic and its one template for every shop
     * operator notice (`CommerceServiceProvider::registerMessageTopics()` /
     * `registerMessageTemplates()`).
     */
    public const string TOPIC = 'commerce.operations';

    public const string TEMPLATE = 'commerce.operations-notice';

    /**
     * The subject kinds `CommerceNoticeSubject` answers for (D-NTF-02).
     */
    public const string SUBJECT_ORDER = 'commerce.order';

    public const string SUBJECT_PAYMENT = 'commerce.payment';

    public const string SUBJECT_VARIANT = 'commerce.product-variant';

    public const string ACTOR = 'commerce:operations-notice';

    /**
     * D-NTF-06's stage-2 delay: the brand's shop managers hear about a notice
     * nobody acknowledged after four hours, never at night.
     */
    public const int SHOP_MANAGER_DELAY_MINUTES = 240;

    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    /**
     * D-NTF-06: the chain every Commerce notice type follows until the
     * operator configures one — stage 1 the operator's admins
     * (`platform.access-admin`), at once; stage 2 the brand's holders of
     * `commerce.manage-products` after 240 minutes with the night pause.
     * `brandOnly` because a brandless notice has no brand team to resolve.
     *
     * @return list<DefaultNoticeStage>
     */
    public static function defaultChain(): array
    {
        return [
            new DefaultNoticeStage(operatorAdmins: true),
            new DefaultNoticeStage(
                delayMinutes: self::SHOP_MANAGER_DELAY_MINUTES,
                pauseAtNight: true,
                permissions: [Permission::ManageProducts->value],
                brandOnly: true,
            ),
        ];
    }

    /**
     * The notice behind `commerce.operations-notice`: the composed
     * `title`/`detail`/`url` the template renders, as before 0.37.0.
     */
    public function raiseNotice(
        OperationsNoticeKind $kind,
        string $brandId,
        string $subjectId,
        string $scope,
        string $title,
        string $detail,
        string $url,
    ): ?RaisedNotice {
        return $this->raise($kind, $brandId, $subjectId, $scope, new OperationsNoticeData(
            kind: $kind,
            title: $title,
            detail: $detail,
            url: $url,
        ));
    }

    /**
     * Raises one notice of `$kind` about `$subjectId` (of the kind's subject
     * type) on `$brandId`. Null when it could not be raised (logged).
     */
    public function raise(OperationsNoticeKind $kind, string $brandId, string $subjectId, string $scope, Data $payload): ?RaisedNotice
    {
        $dedupeKey = self::dedupeKey($kind, $scope);

        try {
            /** @var RaisedNotice */
            return $this->dispatcher->as(Actor::system(self::ACTOR))->dispatch(RaiseNotice::class, new NoticeRequest(
                typeKey: $kind->noticeTypeKey(),
                brandId: $brandId,
                subjectType: $kind->subjectType(),
                subjectId: $subjectId,
                dedupeKey: $dedupeKey,
                payload: $payload,
            ));
        } catch (Throwable $exception) {
            Log::error('A Commerce operations notice could not be raised.', [
                'type' => $kind->noticeTypeKey(),
                'brand_id' => $brandId,
                'subject_id' => $subjectId,
                'dedupe_key' => $dedupeKey,
                'reason' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * `<kind>:<scope>`. A scope a provider reference made too long for the
     * column (255) is hashed rather than cut, so two long keys never collide
     * on a shared prefix.
     */
    public static function dedupeKey(OperationsNoticeKind $kind, string $scope): string
    {
        $key = $kind->value.':'.$scope;

        return strlen($key) <= 255 ? $key : $kind->value.':sha1:'.sha1($scope);
    }
}
