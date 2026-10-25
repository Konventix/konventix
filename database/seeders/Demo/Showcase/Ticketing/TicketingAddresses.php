<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Konventix\Identity\Models\User;

/**
 * Postal addresses for the billing parties that need one (an invoice, a
 * cart over the 250 € ceiling of §33 UStDV): around Stralsund and
 * Greifswald, where the demo venues are, and the same for the same account
 * on every run. No Faker: the production image ships without it
 * (ADR-0049 §1), and staging is seeded from that image.
 */
final class TicketingAddresses
{
    /** @var list<string> */
    private const array STREETS = [
        'Hafenstraße', 'Mühlenstraße', 'Lindenallee', 'Am Markt', 'Fährstraße', 'Wallstraße',
        'Frankenstraße', 'Bahnhofstraße', 'Knieperdamm', 'Langenstraße', 'Domstraße', 'Wolgaster Straße',
    ];

    /** @var list<array{string, string}> */
    private const array PLACES = [
        ['18439', 'Stralsund'], ['18435', 'Stralsund'], ['18437', 'Stralsund'],
        ['17489', 'Greifswald'], ['17491', 'Greifswald'], ['18507', 'Grimmen'],
    ];

    /**
     * @return array{addressLine: string, postalCode: string, city: string}
     */
    public function for(User $account): array
    {
        $seed = (int) sprintf('%u', crc32((string) $account->email));
        [$postalCode, $city] = self::PLACES[$seed % count(self::PLACES)];

        return [
            'addressLine' => sprintf('%s %d', self::STREETS[intdiv($seed, 7) % count(self::STREETS)], 1 + $seed % 48),
            'postalCode' => $postalCode,
            'city' => $city,
        ];
    }
}
