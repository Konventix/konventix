<?php

declare(strict_types=1);

namespace Konventix\Identity\Concerns;

use Konventix\Platform\Legal\SignupLegalTexts;

/**
 * One tick per policy version the brand requires at signup (#350 option A),
 * shared by the two ways into an account — `RegisterData` and
 * `CompleteSocialSignupData` — so they cannot drift on what agreement means.
 *
 * The list is resolved at call time through `app()`, never cached on the
 * class: under Octane the ambient brand changes per request, and a list
 * captured once would ask the next brand's signup for the first brand's texts
 * (`.ai/rules/providers.md`). It comes from Platform's `SignupLegalTexts`
 * contract, not from Compliance's classes, which Identity may not import
 * (ADR-0004, `ArchitectureTest`).
 */
trait SignupConsentRules
{
    /**
     * The values Laravel's `accepted` rule takes, so what validation let
     * through and what counts as ticked are the same set.
     */
    private const array ACCEPTED_VALUES = [true, 1, '1', 'on', 'yes', 'true'];

    /**
     * @return array<string, array<int, string>>
     */
    protected static function signupConsentRules(): array
    {
        $rules = [];

        foreach (app(SignupLegalTexts::class)->required() as $text) {
            $rules["consents.{$text->id}"] = ['accepted'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected static function signupConsentMessages(): array
    {
        $messages = [];

        foreach (app(SignupLegalTexts::class)->required() as $text) {
            $messages["consents.{$text->id}.accepted"] = __('You need to agree to :name to create an account.', ['name' => $text->name]);
        }

        return $messages;
    }

    /**
     * The version ids the form posted as ticked. Whether each one is actually
     * required right now is `SignupLegalTexts::recordAgreement()`'s question.
     *
     * @param  array<string, mixed>  $consents
     * @return list<string>
     */
    protected static function acceptedIdsIn(array $consents): array
    {
        $ids = [];

        foreach ($consents as $id => $value) {
            if (in_array($value, self::ACCEPTED_VALUES, true)) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }
}
