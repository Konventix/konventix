<?php

declare(strict_types=1);

namespace Konventix\Platform\Legal;

use Konventix\Platform\Data\SignupLegalTextData;

/**
 * Which legal texts a new account must agree to, and the record that it did
 * (#350 option A).
 *
 * Compliance owns policies, their versions and consents; Identity owns
 * signup, and may not import Compliance's internals (ADR-0004). So the shape
 * `PublicLegalTexts` (#184) established repeats: Platform declares the
 * contract, Compliance answers it, and Identity never learns what a policy
 * is — it sees version ids, names and URLs, and hands the ticked ids back.
 *
 * Both methods answer for the **ambient** brand, read at call time: signup
 * always runs inside one, and a brand resolved when this service was built
 * would be the wrong one on the next Octane request.
 */
interface SignupLegalTexts
{
    /**
     * The published, effective, consent-requiring versions of the policies
     * this brand reads — the brand's own text shadowing the operator's under
     * the same slug — or `[]` without a brand.
     *
     * @return list<SignupLegalTextData>
     */
    public function required(): array;

    /**
     * Records agreement to every version that is both in `required()` right
     * now and in `$acceptedVersionIds`, and returns how many rows it wrote.
     * An id that is not required right now grants nothing.
     *
     * @param  list<string>  $acceptedVersionIds
     */
    public function recordAgreement(string $subjectId, array $acceptedVersionIds): int;
}
