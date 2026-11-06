<?php

declare(strict_types=1);

namespace Konventix\Registration\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Search\SearchSql;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Lookups\RegistrantDirectory;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\RegistrationsQuery;

/**
 * Registrations in the console search (#677, D-SRC-06): found by what the
 * registrations list searches (`MatchesRegistrations`: organization, billing
 * recipient and e-mail, the registrant's name, e-mail and username) plus a
 * pasted registration id, read through the list's own `RegistrationsQuery`
 * (`registration.view-registrations`), so abandoned checkouts stay out as they
 * do on the list. A hit shows the registrant, their address and organization,
 * the type and the status, as the list does. Every row names a person, so
 * every row is `personal` and a search that returns one is audited (D-SRC-07).
 * With an event picked only that event's registrations are found, the list's
 * `event` filter.
 */
final class RegistrationSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'registration';
    }

    public function type(): string
    {
        return 'registration';
    }

    public function query(): string
    {
        return RegistrationsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $filters = $request->eventId === null ? [] : ['event' => $request->eventId];
        $term = $request->term;
        $registrantTable = (new Registrant)->getTable();

        // The registrant's name sits in a read model: ranked through a subselect.
        $ranked = [...MatchesRegistrations::RANKED, new SearchSql("(select display_name from {$registrantTable} where {$registrantTable}.id = registrations.registrant_user_id)")];

        $rows = LikeTerm::rank(app(ActionDispatcher::class)->as($actor)
            ->query(RegistrationsQuery::class, $request->brandIds, $filters), $term, $ranked)
            ->where(function (Builder $inner) use ($term): void {
                $inner->where(fn (Builder $matching) => MatchesRegistrations::forTerm($matching, $term));

                if (Str::isUlid($term)) {
                    $inner->orWhereKey(Str::lower($term));
                }
            })
            ->orderByDesc('registrations.submitted_at')
            ->limit($request->limit)
            ->get();

        // One read for every registrant on the page, as the list does.
        $registrants = app(RegistrantDirectory::class)->byIds(
            array_values(array_unique($rows->pluck('registrant_user_id')->all())),
        );

        $label = __('Registrations');
        $results = [];

        /** @var Registration $registration */
        foreach ($rows as $registration) {
            $registrant = $registrants->get($registration->registrant_user_id);
            $type = $registration->getRelation('registrationType');
            $address = $registrant === null ? null : $registrant->email;

            $results[] = new SearchResult(
                id: (string) $registration->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $registrant === null ? strtoupper(substr((string) $registration->getKey(), -8)) : $registrant->display_name,
                url: route('admin.registrations.show', $registration->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([$address, $registration->organization_name], static fn (?string $part): bool => $part !== null && $part !== '')),
                badge: $this->statusLabel($registration->status),
                badgeState: match ($registration->status) {
                    RegistrationStatus::Confirmed, RegistrationStatus::Approved => SearchResult::STATE_OK,
                    RegistrationStatus::Submitted => SearchResult::STATE_WARNING,
                    RegistrationStatus::Rejected, RegistrationStatus::Cancelled => SearchResult::STATE_DANGER,
                },
                snippet: $type instanceof RegistrationType ? $type->name : null,
                personal: true,
                exact: $registration->getKey() === Str::lower($term),
            );
        }

        return $results;
    }

    private function statusLabel(RegistrationStatus $status): string
    {
        return match ($status) {
            RegistrationStatus::Submitted => __('Submitted'),
            RegistrationStatus::Approved => __('Approved'),
            RegistrationStatus::Rejected => __('Rejected'),
            RegistrationStatus::Confirmed => __('Confirmed'),
            RegistrationStatus::Cancelled => __('Cancelled'),
        };
    }
}
