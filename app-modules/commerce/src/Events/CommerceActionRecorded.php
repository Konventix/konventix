<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;
use Konventix\Platform\Authorization\AfterCommit;

/**
 * Somebody changed the shop or its settings (#744): Compliance's wildcard
 * subscriber writes the audit entry, naming whoever acted — a person in the
 * console, the person behind an MCP client, or the API token.
 *
 * Actions: `commerce.product.saved`, `commerce.product.deleted`,
 * `commerce.product-category.saved`, `commerce.product-category.deleted`,
 * `commerce.coupon.enabled`, `commerce.coupon.disabled`,
 * `commerce.coupon.archived`, `commerce.coupon-code.disabled`,
 * `commerce.order.payment-booked`, `commerce.order.billing-address-added`,
 * `commerce.order.cancelled-unpaid`,
 * `commerce.waiting-room.settings-saved`, `commerce.brand-settings.saved` and
 * `commerce.bookkeeping.settings-saved`. The subject is the row (the
 * operator for bookkeeping settings); the context holds ids, state and
 * amounts, never a name, an address or a bank detail.
 *
 * Raised through `AfterCommit::dispatch()` only, so a rolled-back write (a
 * dry run) leaves no entry. Payload is scalars and ULIDs (ADR-0004). Not part
 * of the module's public contract.
 */
final readonly class CommerceActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $subjectId,
        public ?string $brandId,
        public array $context = [],
    ) {}

    /** @param array<string, scalar|null> $context */
    public static function dispatch(string $action, string $subjectId, ?string $brandId, array $context = []): void
    {
        AfterCommit::dispatch(new self($action, $subjectId, $brandId, $context));
    }

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->subjectId, brandId: $this->brandId, actorUserId: null, context: $this->context);
    }
}
