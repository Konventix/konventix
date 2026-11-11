<?php

declare(strict_types=1);

namespace Konventix\Platform\Captcha;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\CreateChallengeOptions;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\VerifySolutionOptions;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Issues and verifies self-hosted ALTCHA proof-of-work challenges (#770).
 *
 * Shaped like Support's `CaptchaVerifier` seam (D-SUP-05): `verify(Request,
 * purpose)` answers "may this submission proceed", so a module that wants a
 * challenge later adds a three-line adapter and nothing here changes. It
 * lives in Platform because Identity and Support both depend on Platform and
 * never on each other (ADR-0004).
 *
 * What is signed and what is spent:
 *
 *  - The challenge parameters are HMAC-signed by the library, with a key
 *    derived from `APP_KEY` by HKDF under its own label (no new secret, and
 *    a leaked captcha key opens nothing else). A second, separate derived
 *    key signs the solved key, which makes verification a single HMAC: the
 *    server never re-runs the proof of work it hands out.
 *  - The signed `data` carries the purpose (`signup`, `login`), so a
 *    challenge solved for one form cannot be spent on another, and the
 *    expiry is signed too.
 *  - A solution is single use: its nonce is claimed in the cache until the
 *    challenge would have expired anyway. The cache is the shared one
 *    (Valkey in production), so the claim holds across pods.
 *
 * Nothing here logs or stores the address of the requester or anything the
 * form carried; a failed check is a `false` and nothing else.
 */
final class AltchaChallenges
{
    /** The form field the widget posts its payload in. */
    public const string FIELD = 'altcha';

    private const string SIGNATURE_LABEL = 'konventix/altcha/signature/v1';

    private const string KEY_SIGNATURE_LABEL = 'konventix/altcha/key-signature/v1';

    /**
     * A signed challenge for the widget to fetch: the library's JSON shape.
     *
     * @return array<string, mixed>
     */
    public function issue(string $purpose): array
    {
        $max = (int) config('altcha.max_number');

        return $this->altcha()->createChallenge(new CreateChallengeOptions(
            algorithm: new Pbkdf2,
            cost: (int) config('altcha.cost'),
            counter: random_int(intdiv($max, 2), $max),
            expiresAt: time() + $this->ttlSeconds(),
            data: ['purpose' => $purpose],
        ))->toArray();
    }

    /**
     * Whether the request carries a valid, unspent solution issued for this
     * purpose. Spends it when it does.
     */
    public function verify(Request $request, string $purpose): bool
    {
        $raw = $request->input(self::FIELD);

        return is_string($raw) && $this->verifyPayload($raw, $purpose);
    }

    public function verifyPayload(string $encoded, string $purpose): bool
    {
        try {
            $payload = Payload::fromBase64($encoded);
            $parameters = $payload->challenge->parameters;

            if (($parameters->data['purpose'] ?? null) !== $purpose) {
                return false;
            }

            $result = $this->altcha()->verifySolution(new VerifySolutionOptions(
                payload: $payload,
                algorithm: new Pbkdf2,
            ));
        } catch (Throwable) {
            // A payload the library cannot even read is no solution. Never
            // surface why: the reason is the oracle a forger would want.
            return false;
        }

        if (! $result->verified) {
            return false;
        }

        // Single use. `add` is atomic, so two requests racing the same
        // solution cannot both win. The claim outlives the challenge, so an
        // expired one is refused by its expiry and never needs the claim.
        return $this->store()->add('altcha:spent:'.$parameters->nonce, 1, $this->ttlSeconds() + 60);
    }

    /**
     * The persistent store (spec 0.24.0 §3): an evicted marker would let a
     * spent solution be spent again.
     */
    private function store(): Repository
    {
        return Cache::store((string) config('cache.persistent_store'));
    }

    public function ttlSeconds(): int
    {
        return (int) round((float) config('altcha.ttl_minutes') * 60);
    }

    private function altcha(): Altcha
    {
        return new Altcha(
            hmacSignatureSecret: $this->derive(self::SIGNATURE_LABEL),
            hmacKeySignatureSecret: $this->derive(self::KEY_SIGNATURE_LABEL),
        );
    }

    /**
     * HKDF-SHA256 of the application key under one label: a stable 32-byte
     * key per purpose, none of them the application key itself.
     */
    private function derive(string $label): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return hash_hkdf('sha256', $key, 32, $label);
    }
}
