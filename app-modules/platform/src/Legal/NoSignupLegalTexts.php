<?php

declare(strict_types=1);

namespace Konventix\Platform\Legal;

/**
 * The default binding: nothing to agree to, nothing recorded (#350).
 *
 * An empty default is safe because Compliance is a Kernel module and always
 * binds its answer over this one; Platform only must not depend on provider
 * order, and a contract with no implementation would make every signup
 * throw on an instance where it registered first. Where Compliance is
 * genuinely absent there are no policies either, so "nothing is required"
 * is the honest answer.
 */
final class NoSignupLegalTexts implements SignupLegalTexts
{
    public function required(): array
    {
        return [];
    }

    public function recordAgreement(string $subjectId, array $acceptedVersionIds): int
    {
        return 0;
    }
}
