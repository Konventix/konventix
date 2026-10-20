<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use RuntimeException;

/**
 * The signed reference to one delivery (#562, D1/D4): `lower(ulid) "-" sig`,
 * where `sig` is the first 50 bits of HMAC-SHA256(key, "verp|" . upper(ulid))
 * in lower-case RFC 4648 base32 (10 characters). The key is derived from
 * APP_KEY with HKDF, so nothing is stored: a token is recomputable from the
 * row id. Verification lower-cases the input (MTAs and IMAP servers change the
 * case of local parts) and tries the current key and every
 * `app.previous_keys` entry (a bounce can arrive days after a rotation); a
 * blank or undecodable previous key is skipped, a missing current key throws.
 *
 * Reads the configuration at call time, so it is safe to inject anywhere.
 */
final class VerpToken
{
    public const int LENGTH = 37;

    /** `+` plus the token: what VERP adds to the base local part. */
    public const int VERP_EXTRA = 38;

    private const string ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    public function __construct(private readonly ConfigRepository $config) {}

    public function forMessage(string $messageId): string
    {
        return strtolower($messageId).'-'.$this->signature($this->derive((string) $this->config->get('app.key')), $messageId);
    }

    /** The upper-case delivery ULID the candidate signs, or null. */
    public function verify(string $candidate): ?string
    {
        $candidate = strtolower(trim($candidate));

        if (preg_match('/^([0-9a-z]{26})-([a-z2-7]{10})$/', $candidate, $match) !== 1) {
            return null;
        }

        $messageId = strtoupper($match[1]);

        foreach ($this->keys() as $key) {
            if (hash_equals($this->signature($key, $messageId), $match[2])) {
                return $messageId;
            }
        }

        return null;
    }

    /** `bounces@example.org` → `bounces+<token>@example.org`. */
    public function verpAddress(string $base, string $messageId): string
    {
        $at = strrpos($base, '@');

        if ($at === false || $at === 0) {
            throw new InvalidArgumentException('A VERP base is an address with a local part and an @.');
        }

        return substr($base, 0, $at).'+'.$this->forMessage($messageId).substr($base, $at);
    }

    /** The Message-ID value without angle brackets: `<token>@<from-domain>` (D3). */
    public function messageIdHeader(string $messageId, string $fromAddress): string
    {
        $at = strrpos($fromAddress, '@');
        $domain = $at === false ? '' : substr($fromAddress, $at + 1);

        return $this->forMessage($messageId).'@'.($domain !== '' ? $domain : 'konventix.invalid');
    }

    private function signature(string $key, string $messageId): string
    {
        $mac = hash_hmac('sha256', 'verp|'.strtoupper($messageId), $key, true);
        $bits = '';

        for ($i = 0; $i < 7; $i++) {
            $bits .= str_pad(decbin(ord($mac[$i])), 8, '0', STR_PAD_LEFT);
        }

        $signature = '';

        for ($i = 0; $i < 50; $i += 5) {
            $signature .= self::ALPHABET[(int) bindec(substr($bits, $i, 5))];
        }

        return $signature;
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        $previous = $this->config->get('app.previous_keys', []);
        $keys = [$this->derive((string) $this->config->get('app.key'))];

        foreach (is_array($previous) ? $previous : [] as $appKey) {
            if (! is_string($appKey) || trim($appKey) === '') {
                continue;
            }

            try {
                $keys[] = $this->derive(trim($appKey));
            } catch (RuntimeException) {
                // One broken APP_PREVIOUS_KEYS entry must not stop every bounce.
            }
        }

        return $keys;
    }

    private function derive(string $appKey): string
    {
        if ($appKey === '') {
            throw new RuntimeException('APP_KEY is not set: delivery tokens cannot be signed.');
        }

        $bytes = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;

        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('APP_KEY cannot be decoded: delivery tokens cannot be signed.');
        }

        return hash_hkdf('sha256', $bytes, 32, 'konventix:messaging:verp');
    }
}
