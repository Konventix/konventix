<?php

declare(strict_types=1);

namespace Konventix\Compliance\Legal;

use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Data\SignupLegalTextData;
use Konventix\Platform\Legal\SignupLegalTexts;

/**
 * Compliance's answer to Platform's `SignupLegalTexts` contract (#350 option
 * A): the brand's required published versions, read through
 * `OutstandingConsents::requiredForSignup()` so signup asks for exactly what
 * the `require-consent` gate and the login gate would later demand.
 *
 * The version ids are on the page, as they are on `policies/Required.vue`,
 * but the client can only *narrow* the server's list, never extend it:
 * `recordAgreement()` grants the intersection of "required right now" and
 * "ticked", so a draft id, another brand's id or a made-up ULID grants
 * nothing. It is keyed by version id, not slug, so a version published
 * between rendering and submitting is a fresh 422 rather than an agreement
 * to a text nobody showed.
 *
 * Stateless — the brand is read at call time inside `OutstandingConsents`,
 * so this is safe as a singleton under Octane.
 */
final class PolicySignupLegalTexts implements SignupLegalTexts
{
    public const string CAPTURE_CONTEXT = 'signup';

    public function required(): array
    {
        return array_values(app(OutstandingConsents::class)->requiredForSignup()
            ->map(fn (PolicyVersion $version): SignupLegalTextData => new SignupLegalTextData(
                id: $version->getKey(),
                name: $version->policy->name,
                slug: $version->policy->slug,
                url: route('policies.show', ['slug' => $version->policy->slug], absolute: false),
            ))
            ->all());
    }

    /**
     * One `GrantConsent` per accepted version, each its own transaction:
     * callers wrap this in the transaction that creates the account,
     * otherwise a failure halfway leaves partial grants behind.
     */
    public function recordAgreement(string $subjectId, array $acceptedVersionIds): int
    {
        // A guest is signing up: the agreement is recorded by this path's
        // named actor (step-5 R53), inside the caller's account transaction.
        $dispatcher = app(ActionDispatcher::class)->as(Actor::system('compliance:signup-agreement'));
        $written = 0;

        $accepted = app(OutstandingConsents::class)->requiredForSignup()
            ->whereIn('id', $acceptedVersionIds);

        foreach ($accepted as $version) {
            $consent = $dispatcher->dispatch(GrantConsent::class, $subjectId, $version, self::CAPTURE_CONTEXT);

            if ($consent->wasRecentlyCreated) {
                $written++;
            }
        }

        return $written;
    }
}
