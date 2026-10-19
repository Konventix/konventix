<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Support\Data\SupportContextData;
use Konventix\Support\Data\SupportRequestInputData;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;

/**
 * The module's one public write (design §6.4): a stranger on a brand host,
 * an operator in the console, anybody at all files a report.
 *
 * An `AuthorizingAction` with `Capability::Authenticated` (ADR-0015): a
 * signed-in person opens a report for themselves — the row rule below — and
 * the public form, which anybody at all may use, dispatches as the system
 * actor `support:guest-open`. A report channel that required a capability
 * would be a channel the people who find the bugs cannot reach (ADR-0063);
 * what stands in place of one is the endpoint's own defence in depth — the
 * two rate limits, the honeypot and the captcha seam of §6.4 — and all of it
 * lives in the controller, before the dispatch, so this Action stays the one
 * thing it should be: the write, in a transaction, followed by the event.
 *
 * The event is dispatched **after** the transaction commits, not inside it.
 * Its three listeners send mail, count metrics and — in S2 — feed the
 * console; a rollback after any of that has happened would leave an
 * operator notified about a report that does not exist.
 *
 * `email` is stored only for a guest. An account's address belongs to
 * Identity and is reachable from the account id whenever a mail needs it
 * (Messaging's recipient read model does exactly that), so copying it here
 * would be a second, ageing copy of somebody's personal data in a table
 * that keeps rows for 180 days after closing.
 */
final class OpenSupportRequest implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * Only for yourself: a person's `userId` is their own id. The guest form
     * passes `null` as the system actor `support:guest-open` and passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $userId = $arguments['userId'] ?? $arguments[2] ?? null;

        return is_string($userId) && $userId === $actor->id;
    }

    public function handle(
        SupportRequestInputData $input,
        SupportContextData $context,
        ?string $userId,
        ?string $brandId,
    ): SupportRequest {
        $categories = array_map(
            fn (SupportCategory $category): string => $category->value,
            $input->selectedCategories(),
        );

        $request = DB::transaction(fn (): SupportRequest => SupportRequest::query()->create([
            // Provenance, never a scope (ADR-0050 §1): null means the
            // report was filed on the operator console.
            'filed_on_brand_id' => $brandId,
            'user_id' => $userId,
            'email' => $this->guestEmail($userId, $input->email),
            'contact_consent' => $input->contactConsent,
            'categories' => $categories,
            'message' => $input->message,
            'state' => SupportRequestState::Received,
            'is_known_issue' => false,
            'context' => $context,
        ]));

        // The `support.request` record of design §10.6. It carries ids and
        // nothing else: the message and the address are personal data and
        // `.ai/rules/observability.md` keeps both out of every log sink.
        // Both correlation ids are here on purpose — that is what makes a
        // report findable from the logs *and* the logs findable from the
        // report (ADR-0056).
        Log::info('support.request', [
            'request_id' => $request->getKey(),
            'reference' => $request->reference(),
            'categories' => implode(',', $categories),
            'page_correlation_id' => $context->pageCorrelationId,
            'submit_correlation_id' => $context->submitCorrelationId,
            'release' => $context->release,
            'reported_route' => $context->route,
        ]);

        event(new SupportRequestOpened(
            requestId: $request->getKey(),
            brandId: $brandId,
            userId: $userId,
            categories: $categories,
            release: $context->release,
        ));

        return $request;
    }

    /**
     * A guest's address, lower-cased, or null when they left none (#531) —
     * never an empty string. An account's address belongs to Identity.
     */
    private function guestEmail(?string $userId, ?string $email): ?string
    {
        if ($userId !== null) {
            return null;
        }

        $email = trim((string) $email);

        return $email === '' ? null : Str::lower($email);
    }
}
