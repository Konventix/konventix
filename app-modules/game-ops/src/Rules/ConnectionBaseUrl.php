<?php

declare(strict_types=1);

namespace Konventix\GameOps\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Design §8.4: a connection URL is `https`, or plain `http` only for an
 * in-cluster Service (`*.svc.cluster.local`) or `localhost` (the Prism mock).
 * Anything else would send a bearer token or an RCON password over the
 * network in clear text.
 */
final class ConnectionBaseUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            $fail(__('Enter a full URL, such as https://spawnpoint.example.org.'));

            return;
        }

        $parts = parse_url($value);

        // Userinfo, a query or a fragment would carry a credential or an
        // access key into the clear-text `base_url` the browser is sent; a
        // backslash or `@` is how `http://localhost@attacker.test` fakes a host.
        if ($parts === false
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
            || preg_match('/[@?#\\\\\s]/', $value) === 1) {
            $fail(__('The URL must not contain credentials, a query or a fragment.'));

            return;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme === 'https') {
            return;
        }

        if ($scheme === 'http' && ($host === 'localhost' || str_ends_with($host, '.svc.cluster.local'))) {
            return;
        }

        $fail(__('Use https, or http only for an in-cluster service (*.svc.cluster.local) or localhost.'));
    }
}
