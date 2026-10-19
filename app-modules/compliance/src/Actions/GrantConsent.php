<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Events\ConsentGranted;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Brands\BrandContext;

/**
 * Records a subject's agreement to a PolicyVersion and emits ConsentGranted.
 *
 * `subjectId` is not validated against any table on purpose — Compliance
 * never queries a foreign table (ADR-0004), and the subject may not have an
 * account at all (see Consent's docblock / decision-log Round 5 D-REG-08).
 *
 * Granting twice returns the consent already on record instead of writing a
 * second row: a double-submitted consent form, or a page reloaded after the
 * POST, is one agreement, and duplicate rows would make "when did they
 * agree" ambiguous and notify listeners twice. With no order in the
 * `bindingContext` snapshot the rule is one agreement per (subject, live
 * version), and any live row satisfies it; signup, the consent screen,
 * registration and the import land here. With an order the rule is one
 * agreement per (subject, live version, order): a second purchase is a
 * second declaration and gets its own dated row, while a double-submitted or
 * retried checkout of the same order is still one. A row without an order
 * never stands in for an order's row, because it cannot prove agreement
 * *for that purchase* (#192). A *re-grant after withdrawal* is a different
 * fact and does create a new row — the withdrawn one stays as the record of
 * the period in between.
 *
 * Since ADR-0066 the caller may also say *why* the text was asked for
 * (D-CPL-09): `policyBindingId` names the binding that made it applicable and
 * `bindingContext` snapshots the scalars the resolution ran on. Both are
 * evidence, not a read model — read back on one row to answer "why was this
 * person asked, and for which purchase", never queried to find
 * registrations. Both default to null, which is what an unbound resolution
 * passes and what every row written before that migration carries.
 *
 * The idempotent branch does **not** rewrite them: the row already records
 * the moment somebody agreed, and a second click from another page is not a
 * second agreement that may restate the reason for the first.
 *
 * `ConsentGranted` is dispatched through `DB::afterCommit()`, never inside
 * the transaction (.ai/rules/src.md). Since #350 this Action runs nested
 * inside account creation, and a rollback there — a duplicate username, a
 * later guard — must not leave a counted grant behind in the listeners'
 * metrics for a consent row that never existed.
 */
final class GrantConsent implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * Step 5 (R62): a person agrees only for themselves; the signup, checkout
     * and declaration paths and the imports dispatch as system actors.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System
            || ($actor->type === ActorType::User && ($arguments[0] ?? null) === $actor->id);
    }

    /**
     * @param  array<string, mixed>|null  $bindingContext
     */
    public function __invoke(
        string $subjectId,
        PolicyVersion $policyVersion,
        string $captureContext,
        ?CarbonInterface $grantedAt = null,
        ?string $policyBindingId = null,
        ?array $bindingContext = null,
    ): Consent {
        return DB::transaction(function () use ($subjectId, $policyVersion, $captureContext, $grantedAt, $policyBindingId, $bindingContext): Consent {
            $grantedAt ??= now();

            $orderId = self::orderIdOf($bindingContext);

            // Filtered in PHP on purpose: `binding_context` is evidence read
            // back on a row, never a query predicate (D-CPL-09), and the
            // (subject, version) index already narrows this to a handful.
            /** @var Consent|null $existing */
            $existing = Consent::query()
                ->where('subject_id', $subjectId)
                ->where('policy_version_id', $policyVersion->id)
                ->whereNull('withdrawn_at')
                ->get()
                ->first(fn (Consent $consent): bool => $orderId === null
                    || self::orderIdOf($consent->binding_context) === $orderId);

            if ($existing !== null) {
                return $existing;
            }

            $consent = Consent::create([
                'subject_id' => $subjectId,
                'policy_version_id' => $policyVersion->id,
                'capture_context' => $captureContext,
                'granted_at' => $grantedAt,
                'policy_binding_id' => $policyBindingId,
                'binding_context' => $bindingContext,
            ]);

            $event = new ConsentGranted(
                consentId: $consent->id,
                subjectId: $subjectId,
                policyId: $policyVersion->policy_id,
                versionId: $policyVersion->id,
                brandId: $consent->brand_id,
                grantedAt: $grantedAt->toIso8601String(),
                captureContext: $captureContext,
            );

            // Deferred to the outermost commit (see the class docblock), with
            // the ambient brand captured now and restored around the dispatch:
            // by the time it runs a wrapping caller's own withBrand() block may
            // already have put the previous brand back.
            $brand = app(BrandContext::class)->current();

            DB::afterCommit(static function () use ($event, $brand): void {
                if ($brand === null) {
                    event($event);

                    return;
                }

                app(BrandContext::class)->withBrand($brand, static function () use ($event): void {
                    event($event);
                });
            });

            return $consent;
        });
    }

    /**
     * The order a snapshot names, or null. `BindingContext::toArray()` always
     * carries the key, null for a registration, so null and empty both mean
     * "no order" rather than a value to match on.
     *
     * @param  array<string, mixed>|null  $bag
     */
    private static function orderIdOf(?array $bag): ?string
    {
        $orderId = $bag['order_id'] ?? null;

        return is_string($orderId) && $orderId !== '' ? $orderId : null;
    }
}
