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
 */
final class EntrantNoticeData extends Data
{
    public function __construct(
        public readonly string $competitionName,
        public readonly string $teamName,
        public readonly string $detail,
        public readonly ?string $roundLabel = null,
        public readonly ?string $opponentName = null,
    ) {}
}
