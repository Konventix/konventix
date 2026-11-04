<?php

declare(strict_types=1);

namespace Konventix\Registration\Reconciliation;

use Carbon\CarbonInterface;
use Konventix\Platform\Reconciliation\DriftSource;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * Registration's answers to the read-model reconciliation (#172, ADR-0004):
 * its own registrations and their types' settlement rules, as scalars. Reads
 * only, keyset-paged, no row lock.
 */
final class RegistrationDriftSource implements DriftSource
{
    public function provides(): array
    {
        return ['registration.confirmed-admitting-registrations', 'registration.registrations'];
    }

    public function scan(string $scan, ?string $after, int $limit, CarbonInterface $settledBefore, ?string $brandId): array
    {
        // Only a type whose grants hold an admission is expected to have one;
        // the grants are a typed JSON column, so that is judged per row.
        return array_values(Registration::withoutBrandScope()
            ->with('registrationType')
            ->where('status', RegistrationStatus::Confirmed->value)
            ->where('confirmed_at', '<=', $settledBefore)
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Registration $registration): array => [
                'id' => $registration->id,
                'brand_id' => $registration->brand_id,
                'admits' => $registration->registrationType?->grants->toCollection()
                    ->contains(fn ($grant): bool => $grant->kind === GrantKind::Admission) ?? false,
            ])
            ->all());
    }

    public function lookup(string $lookup, array $keys): array
    {
        $facts = [];

        foreach (Registration::withoutBrandScope()->with('registrationType')->whereIn('id', $keys)->get() as $registration) {
            $facts[$registration->id] = [
                'status' => $registration->status->value,
                'settlement' => $registration->registrationType?->settlement->value,
                'confirmation_gate' => $registration->registrationType?->confirmation_gate->value,
            ];
        }

        return $facts;
    }
}
