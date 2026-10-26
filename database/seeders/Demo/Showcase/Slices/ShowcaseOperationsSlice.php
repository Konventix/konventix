<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\Operations\OperationsCompliance;
use Database\Seeders\Demo\Showcase\Operations\OperationsIdentity;
use Database\Seeders\Demo\Showcase\Operations\OperationsMessaging;
use Database\Seeders\Demo\Showcase\Operations\OperationsStaff;
use Database\Seeders\Demo\Showcase\Operations\OperationsSupport;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\Policy;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Support\Models\SupportRequest;

/**
 * Slice 6 of the showcase (wave 2): **Messaging**, **Support**,
 * **Compliance** and **Identity**. Runs last in every phase, so it sees
 * what the others did.
 *
 * What STORY.md expects from it, and where it is seeded:
 *
 * - Messaging ({@see OperationsMessaging}): the brand's mail settings on the
 *   application mailer, three German template overrides, suppressions (one
 *   lifted) and a mail opt-out in `setUp()`; a delivery log with every
 *   status, two real bounces and inbox notices for the personas (unread,
 *   read, archived) in `finish()`.
 * - Support ({@see OperationsSupport}): requests in every state but
 *   `received` and in every category, filed on the demo brand by showcase
 *   accounts and guests, with internal and external replies, an
 *   assignment, a known issue and an external reference. What happened at Demo-LAN Live is seeded with the live
 *   edition (phase `Live`), the purchase trouble with Demo-LAN Vorverkauf,
 *   the duplicate-account request in `finish()`.
 * - Compliance ({@see OperationsCompliance}): brand policies with versions
 *   and bindings, consents, a withdrawal on each path, the brand's retention
 *   rules and data requests (export done, refused, three left open) in
 *   `finish()`. The concluded edition's retention clock starts by itself on
 *   `EventConcluded`; none of the rules is short enough to purge the
 *   archived edition's history overnight.
 * - Identity ({@see OperationsIdentity}): one locked account and a pair of
 *   accounts with one name in `finish()`; the third, an undeliverable
 *   address, comes with the hard bounce.
 * - Not seeded (operator-level, D-DEMO-06): API tokens, support escalation
 *   stages and groups, login providers, operator mail and bounce settings.
 *
 * Why most of it waits for `finish()`: it is brand-wide, it refers to the
 * other slices' people and events, and a required text, a bound policy or a
 * locked account must not stand in the way of the registrations, orders and
 * seats the earlier slices place through the production Actions.
 *
 * Support's model is operator-wide (not `BelongsToBrand`): every request is
 * filed with the demo brand's id and a showcase account.
 * `support:purge-requests` deletes closed requests 180 days after
 * `closed_at`, so no closure here is older than two weeks.
 *
 * Known side effects of a real report, kept because they are the module at
 * work: the operators' escalation stage 1 is told about each new request
 * (console bell and, on staging, Mailpit), `purchase_affected` requests count
 * towards `KonventixSupportPurchaseAffected`. No request is left in
 * `received`: `KonventixSupportUnseen` (the oldest unseen request older
 * than an hour) would fire on staging until somebody opened it, so every
 * request is at least `seen`; a reader files their own to see `received`.
 */
final class ShowcaseOperationsSlice implements ShowcaseSlice
{
    public function __construct(
        private readonly OperationsStaff $staff,
        private readonly OperationsMessaging $messaging,
        private readonly OperationsSupport $support,
        private readonly OperationsCompliance $compliance,
        private readonly OperationsIdentity $identity,
    ) {}

    public function setUp(ShowcaseContext $context): void
    {
        $this->staff->desk($context);
        $this->messaging->setUp($context);
    }

    /**
     * Support requests belong to the event days of the edition they were
     * filed for: Live's during the event, Vorverkauf's once its sale has
     * been running. Both are written in phase `Live`, when the people they
     * are about have everything they need.
     */
    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        if ($phase !== ShowcasePhase::Live) {
            return;
        }

        match ($event->stage) {
            ShowcaseStage::Live => $this->support->live($context, $event),
            ShowcaseStage::Presale => $this->support->presale($context, $event),
            default => null,
        };
    }

    public function finish(ShowcaseContext $context): void
    {
        $this->identity->finish($context);
        $this->support->general($context);
        $this->messaging->finish($context);
        $this->compliance->finish($context);

        $this->summarise($context);
    }

    /**
     * One line for the console: what the brand holds now, found or made.
     */
    private function summarise(ShowcaseContext $context): void
    {
        $brandId = (string) $context->brand()->getKey();

        $context->note(sprintf(
            'Operations: %d support requests, %d delivery-log rows, %d notices, %d policies, %d data requests.',
            SupportRequest::query()->where('filed_on_brand_id', $brandId)->count(),
            MessageRecord::query()->count(),
            InboxNotification::query()->count(),
            Policy::query()->count(),
            DataSubjectRequest::query()->where('filed_on_brand_id', $brandId)->count(),
        ));
    }
}
