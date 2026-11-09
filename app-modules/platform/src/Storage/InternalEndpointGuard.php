<?php

declare(strict_types=1);

namespace Konventix\Platform\Storage;

use Closure;

/**
 * Whether an object-storage endpoint points at the instance's own network
 * (S1, access review 2026-11-07). A token that may set a brand's storage
 * makes the app's S3 client talk to whatever host it names, so on the token
 * route the endpoint may not be loopback, link-local, private, reserved or a
 * single-label name (`valkey`, `localhost`): the host is resolved and the
 * addresses compared, IPv6 and odd IPv4 spellings (`127.1`, `0x7f.1`,
 * `2130706433`, `::ffff:10.0.0.5`) included.
 *
 * A name that does not resolve is refused too: it has no address to judge, and
 * its owner could give it an internal one right after saving.
 *
 * This is a check at save time. Against a name whose DNS answer changes later
 * (rebinding) `DiskResolver` runs it again when a brand's disk is built, when
 * `platform.storage.recheck_endpoint_on_build` is on (#753, off by default).
 *
 * An instance that really uses an internal S3 endpoint lists its host in
 * `platform.storage.allowed_endpoint_hosts` (empty by default). The console
 * is not checked: an operator may have such an endpoint today.
 */
final class InternalEndpointGuard
{
    /** @var Closure(string): list<string> */
    private readonly Closure $resolver;

    /** @param  (Closure(string): list<string>)|null  $resolver  Host name to addresses; defaults to DNS (A and AAAA). */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::dns(...);
    }

    public function refuses(string $endpoint): bool
    {
        $host = parse_url($endpoint, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return true;
        }

        // A trailing dot is the same name to a resolver, and would slip past the name checks below.
        $host = rtrim(mb_strtolower(trim($host, '[]')), '.');

        if (in_array($host, $this->allowedHosts(), true)) {
            return false;
        }

        if (str_contains($host, ':')) {
            return $this->internalAddress($host);
        }

        $v4 = $this->legacyIpv4($host);

        if ($v4 === false) {
            return true; // Looks like a number but is not a valid address: refuse rather than guess.
        }

        if ($v4 !== null) {
            return $this->internalAddress($v4);
        }

        if (! str_contains($host, '.') || $this->internalName($host)) {
            return true;
        }

        $addresses = ($this->resolver)($host);

        if ($addresses === []) {
            return true;
        }

        foreach ($addresses as $address) {
            if ($this->internalAddress($address)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function allowedHosts(): array
    {
        /** @var mixed $configured */
        $configured = config('platform.storage.allowed_endpoint_hosts', []);

        return array_values(array_map(
            static fn (mixed $host): string => mb_strtolower(trim((string) $host)),
            is_array($configured) ? $configured : [],
        ));
    }

    private function internalName(string $host): bool
    {
        foreach (['.localhost', '.local', '.internal', '.lan', '.home.arpa', '.svc', '.cluster.local'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * IPv4 the way inet_aton reads it: one to four parts, decimal, octal
     * (`0177`) or hex (`0x7f`), the last part filling the remaining bytes.
     * Null when the host is not made of such parts (a name), false when it
     * is but is not an address.
     */
    private function legacyIpv4(string $host): string|false|null
    {
        $parts = explode('.', rtrim($host, '.'));

        foreach ($parts as $part) {
            if (preg_match('/^(0x[0-9a-f]*|[0-9]+)$/i', $part) !== 1) {
                return null;
            }
        }

        if (count($parts) > 4) {
            return false;
        }

        $numbers = [];

        foreach ($parts as $part) {
            if (preg_match('/^0x/i', $part) === 1) {
                $digits = substr($part, 2);

                if ($digits === '' || ! ctype_xdigit($digits)) {
                    return false;
                }

                $numbers[] = hexdec($digits);
            } elseif (strlen($part) > 1 && $part[0] === '0') {
                if (preg_match('/^[0-7]+$/', $part) !== 1) {
                    return false;
                }

                $numbers[] = octdec($part);
            } else {
                $numbers[] = (int) $part;
            }
        }

        $last = array_pop($numbers);
        $value = 0;

        foreach ($numbers as $number) {
            if ($number > 255) {
                return false;
            }

            $value = ($value << 8) | (int) $number;
        }

        $remaining = 4 - count($numbers);

        if ($last >= 2 ** (8 * $remaining)) {
            return false;
        }

        $value = ($value << (8 * $remaining)) | (int) $last;

        return long2ip($value) ?: false;
    }

    private function internalAddress(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 16) {
            // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::/96) carry an IPv4 address in the tail.
            $head = substr($packed, 0, 12);

            if ($head === str_repeat("\0", 10)."\xff\xff" || $head === hex2bin('0064ff9b0000000000000000')) {
                return $this->internalAddress((string) inet_ntop(substr($packed, 12)));
            }

            $first = ord($packed[0]);
            $second = ord($packed[1]);

            // ::, ::1, fe80::/10, fc00::/7, fec0::/10 (old site-local), ff00::/8 (multicast), 2001:db8::/32.
            return $packed === str_repeat("\0", 16)
                || $packed === str_repeat("\0", 15)."\x01"
                || ($first === 0xFE && ($second & 0xC0) >= 0x80)
                || ($first & 0xFE) === 0xFC
                || $first === 0xFF
                || ($first === 0x20 && $second === 0x01 && substr($packed, 2, 2) === "\x0d\xb8");
        }

        [$a, $b] = [ord($packed[0]), ord($packed[1])];

        return $a === 0
            || $a === 10
            || $a === 127
            || ($a === 100 && ($b & 0xC0) === 64)
            || ($a === 169 && $b === 254)
            || ($a === 172 && ($b & 0xF0) === 16)
            || ($a === 192 && $b === 168)
            || ($a === 192 && $b === 0 && ord($packed[2]) === 0)
            || ($a === 198 && ($b & 0xFE) === 18)
            || $a >= 224;
    }

    /** @return list<string> */
    private static function dns(string $host): array
    {
        $records = @dns_get_record($host.'.', DNS_A | DNS_AAAA);

        if (! is_array($records)) {
            return [];
        }

        $addresses = [];

        foreach ($records as $record) {
            foreach (['ip', 'ipv6'] as $key) {
                if (isset($record[$key]) && is_string($record[$key])) {
                    $addresses[] = $record[$key];
                }
            }
        }

        return $addresses;
    }
}
