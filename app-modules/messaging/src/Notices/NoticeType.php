<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use InvalidArgumentException;
use Konventix\Messaging\Contracts\NoticeSummary;

/**
 * A kind of orga notice a module raises (D-NTF-02), declared at boot in the
 * module's ServiceProvider like a `Topic`, in its `registerNoticeTypes()`
 * hook, next to the `NoticeSubject` of the subject kind:
 *
 * ```php
 * $types = $this->app->make(NoticeTypeRegistry::class);
 * $types->registerSubject('commerce.order', OrderNoticeSubject::class);
 * $types->register(new NoticeType(
 *     key: 'commerce.payment-failed',
 *     label: 'Payment failed',
 *     topicKey: 'commerce.operations',
 *     templateKey: 'commerce.operations-notice',
 *     subjectType: 'commerce.order',
 *     defaultDelivery: NoticeDelivery::Chain,
 *     defaultChain: [
 *         new DefaultNoticeStage(operatorAdmins: true),
 *         new DefaultNoticeStage(delayMinutes: 240, pauseAtNight: true, permissions: ['commerce.manage-products'], brandOnly: true),
 *     ],
 * ));
 * ```
 *
 * The template and the payload stay the module's (ADR-0048 point 3); the
 * topic decides channels and preferences as for any send (ADR-0041), and
 * every stage notice is sent `urgent` (D-ESC-07). `subjectType` names the
 * `NoticeSubject` the module registered for it, which answers visibility and
 * the subject's own reaction. `summary` builds the daily summary payload
 * (D-NTF-07); without one, Messaging's generic summary lists the entries.
 *
 * `acknowledgeable` is D-NTF-04's opt-out: a type whose subject has
 * reactions of its own (Support: seen, assigned, a staff message, a state
 * change) sets it to false, and Messaging then offers no "acknowledge" for
 * it anywhere — no signed link in the mail, no button in the inbox or on the
 * timeline, and `AcknowledgeNotice` refuses it. Its chain stops on the
 * subject's own reaction alone (`NoticeSubject::hasReaction()`).
 */
final readonly class NoticeType
{
    /**
     * @param  list<DefaultNoticeStage>  $defaultChain
     * @param  class-string<NoticeSummary>|null  $summary
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $topicKey,
        public string $templateKey,
        public string $subjectType,
        public NoticeDelivery $defaultDelivery = NoticeDelivery::Chain,
        public array $defaultChain = [],
        public ?string $summary = null,
        public bool $acknowledgeable = true,
    ) {
        if (preg_match('/^[a-z0-9-]+\.[a-z0-9.-]+$/', $key) !== 1 || strlen($key) > 100) {
            throw new InvalidArgumentException(sprintf('Notice type key [%s] must read "<module>.<kind>" (at most 100 characters).', $key));
        }

        if (count($defaultChain) > ChainLimits::MAX_STAGES) {
            throw new InvalidArgumentException(sprintf('Notice type [%s] declares more than %d default stages.', $key, ChainLimits::MAX_STAGES));
        }

        if ($summary !== null && ! is_subclass_of($summary, NoticeSummary::class)) {
            throw new InvalidArgumentException(sprintf('The summary of notice type [%s] does not implement NoticeSummary.', $key));
        }
    }

    /**
     * Whether a subject of this kind is what the type is about — checked by
     * `RaiseNotice`, so a module cannot raise a notice its `NoticeSubject`
     * would be asked about the wrong row for.
     */
    public function isAbout(string $subjectType): bool
    {
        return $subjectType === $this->subjectType;
    }
}
