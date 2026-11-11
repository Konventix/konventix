<?php

declare(strict_types=1);

namespace Konventix\Identity\BotGuard;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Konventix\Identity\Data\BotGuardData;

/**
 * The signed time stamp a sign-up form carries (#767, D-BOT-02).
 *
 * Issued when the form is delivered (`Fortify::registerView()`, the social
 * completion page) and handed back unchanged by the browser. It proves two
 * things without a session or a table: the form really was delivered by us,
 * and how long ago. A script that posts straight to the endpoint has no stamp;
 * one that fetched a form and posts at once is younger than the minimum fill
 * time; one that fetched a stamp once and replays it is refused because a
 * stamp is single-use (a nonce inside it is remembered until the stamp would
 * be too old anyway).
 *
 * `<issued-at>.<nonce>.<hmac>`, the HMAC over the purpose, time and nonce with
 * the application key. The purpose keeps a stamp of the e-mail form from
 * opening the social completion, and the other way round.
 *
 * The clock is `now()`, so tests move it with `travel()`.
 */
final class SignupFormStamp
{
    /** The hidden field a human never fills (the support form's idea, D-SUP-05). */
    public const string HONEYPOT_FIELD = 'homepage';

    public const string STAMP_FIELD = 'signup_stamp';

    public const string ERROR_KEY = 'signup_guard';

    public function enabled(): bool
    {
        return (bool) config('identity.bot_guard.signup_form.enabled');
    }

    public function minFillSeconds(): int
    {
        return max(0, (int) config('identity.bot_guard.signup_form.min_fill_seconds'));
    }

    /**
     * What the form page needs, or null while the guard is off: the page then
     * renders no hidden fields at all.
     */
    public function props(string $purpose): ?BotGuardData
    {
        if (! $this->enabled()) {
            return null;
        }

        return new BotGuardData($this->issue($purpose), self::HONEYPOT_FIELD, self::STAMP_FIELD);
    }

    public function issue(string $purpose): string
    {
        $issuedAt = now()->getTimestamp();
        $nonce = Str::random(16);

        return $issuedAt.'.'.$nonce.'.'.$this->signature($purpose, $issuedAt, $nonce);
    }

    /**
     * Checks a submitted stamp and spends it.
     *
     * @return 'ok'|'invalid'|'too_fast'|'expired'
     */
    public function spend(mixed $submitted, string $purpose): string
    {
        if (! is_string($submitted) || substr_count($submitted, '.') !== 2) {
            return 'invalid';
        }

        [$issuedAt, $nonce, $signature] = explode('.', $submitted);

        if (! ctype_digit($issuedAt) || $nonce === '' || ! hash_equals($this->signature($purpose, (int) $issuedAt, $nonce), $signature)) {
            return 'invalid';
        }

        $age = now()->getTimestamp() - (int) $issuedAt;
        $maxAge = (int) config('identity.bot_guard.signup_form.max_age_seconds');

        if ($age > $maxAge) {
            return 'expired';
        }

        if ($age < $this->minFillSeconds()) {
            // Not spent: the refusal sends the person back to the form, which
            // brings a fresh stamp anyway, and a human who pressed the button
            // early may press it again with this one.
            return 'too_fast';
        }

        // Single use. `add` is atomic on the stores that matter (redis), so two
        // posts of one stamp cannot both pass.
        if (! Cache::add('identity:signup-stamp:'.$nonce, 1, $maxAge)) {
            return 'invalid';
        }

        return 'ok';
    }

    private function signature(string $purpose, int $issuedAt, string $nonce): string
    {
        return hash_hmac('sha256', $purpose.'|'.$issuedAt.'|'.$nonce, (string) config('app.key'));
    }
}
