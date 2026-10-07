<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;

/**
 * The payload behind the two messages §5.4 owes people: "you have been put on
 * a team" and "your team did not make the field".
 *
 * A typed object rather than a free-form array (ADR-0009), and names rather
 * than ULIDs — a person reading a mail needs to know which tournament and
 * which team, not which row. The names come from the models the Action
 * already has in hand; the *people's* names, where a template ever needs
 * them, come from `ParticipantProfile` and never from Identity.
 *
 * `detail` is the **English catalog-key sentence**, not a rendered one
 * (#338): an Action fills it in from a literal it never translates
 * (`WithdrawalReason::sentence()` for the withdrawal case), and the
 * `competition.*` template bodies call `{{ __($detail) }}` themselves, which
 * `TemplateRenderer` runs inside the envelope's own locale. An Action that
 * called `__()` before handing the sentence to this class would bake in the
 * acting request's locale, not the recipient's — exactly the bug this field
 * exists to avoid.
 *
 * `bracketLabel`/`bracketLabelParams` and `roundLabel`/`roundLabelParams`
 * are the same `titleParams` shape `support.request-notice` uses
 * (`SupportNoticeData`), for the same reason and for one more: `CallToPlay`
 * used to resolve a round label with `__()` at the moment the desk pressed
 * the button, in the desk's own locale, so a German participant read an
 * English round name whenever the desk ran in English and vice versa. Each
 * is an **English catalog key plus its `:placeholder` values**, never a
 * rendered string, so `{{ __($bracketLabel, $bracketLabelParams) }}` and
 * `{{ __($roundLabel, $roundLabelParams) }}` in `competition.call-to-play`'s
 * body resolve in the recipient's own locale, inside `TemplateRenderer`'s
 * `Locales::within()` — and stay inside `TemplateOverrideGuard`'s allowed
 * `{{ __($field, $field) }}` echo shape, which a literal string or a
 * concatenated label built in the Action (or in a `@php` block the guard
 * refuses outright) would not. `bracketLabel` is null for every
 * one-bracket format; the body hides the bracket prefix with `@isset`
 * rather than rendering an empty translation.
 *
 * `url` is the **absolute brand-host link** the notice points at (#433): the
 * participant match page for a match notice, the tournament page for an entry
 * notice. Messaging's in-app row and push channel read `payload['url']` for
 * the bell link and the click target; the mail bodies show it under `@isset`.
 */
final class EntrantNoticeData extends Data
{
    /**
     * @param  array<string, string>  $bracketLabelParams
     * @param  array<string, string>  $roundLabelParams
     */
    public function __construct(
        public readonly string $competitionName,
        public readonly string $teamName,
        public readonly string $detail,
        public readonly ?string $bracketLabel = null,
        public readonly array $bracketLabelParams = [],
        public readonly ?string $roundLabel = null,
        public readonly array $roundLabelParams = [],
        public readonly ?string $opponentName = null,
        public readonly ?string $url = null,
    ) {}
}
