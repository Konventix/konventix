<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

/**
 * An address as the "your address no longer receives mail" form shows it
 * (#529): enough for the person to recognise it, not enough for a shoulder
 * surfer to copy it. `jonas.meier@hochschule.example` reads
 *
 * `jo***@hochschule.example`.
 */
final class MaskedEmail
{
    public static function of(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false) {
            return '***';
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at);
        $keep = min(2, max(0, mb_strlen($local) - 1));

        return mb_substr($local, 0, $keep).'***'.$domain;
    }
}
