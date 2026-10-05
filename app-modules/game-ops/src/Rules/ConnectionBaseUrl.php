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

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($value, PHP_URL_HOST));

        if ($scheme === 'https') {
            return;
        }

        if ($scheme === 'http' && ($host === 'localhost' || str_ends_with($host, '.svc.cluster.local'))) {
            return;
        }

        $fail(__('Use https, or http only for an in-cluster service (*.svc.cluster.local) or localhost.'));
    }
}
