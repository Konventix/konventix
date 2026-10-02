<?php

declare(strict_types=1);

namespace Konventix\Platform\Legal;

use Illuminate\Http\Request;

/**
 * The binding context of the act a request is about to perform, handed to
 * Compliance's `require-contract-consent` gate as a request attribute
 * (ADR-0066 §6.5, GitLab #380).
 *
 * The gate is Compliance's and the act is the owning module's: only
 * Admission knows which event a claim link's admission belongs to, only
 * Registration knows a waitlist entry's event and registration type. The
 * shape `PublicLegalTexts` and `SignupLegalTexts` established repeats one
 * level down — Platform names the hand-off, the owning module fills it from
 * a small middleware of its own placed between `signed` and the gate, and
 * Compliance reads it back. Neither side imports the other (ADR-0004).
 *
 * The bag is the same opaque array of scalars the checkout and the
 * registration form already carry (`event_id`, `registration_type_ids`,
 * `entry_condition_ids`, …), which Compliance rebuilds with
 * `BindingContext::ofArray()`. The owning module never learns that a policy
 * exists; it only says which act this is. No bag means "this act names
 * nothing beyond the brand", and the gate asks exactly what it asked before.
 *
 * A request attribute rather than the session: the context belongs to this
 * one request. Compliance decides whether it has to survive the redirect to
 * the interstitial, and parks it there itself.
 */
final class ActBindingContext
{
    public const string ATTRIBUTE = 'konventix.act_binding_context';

    /**
     * @param  array<string, mixed>  $bag
     */
    public static function attach(Request $request, array $bag): void
    {
        $request->attributes->set(self::ATTRIBUTE, $bag);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function of(Request $request): ?array
    {
        $bag = $request->attributes->get(self::ATTRIBUTE);

        return is_array($bag) && $bag !== [] ? $bag : null;
    }
}
