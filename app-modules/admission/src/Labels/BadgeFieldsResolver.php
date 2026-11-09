<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Admission\Support\SeatWording;
use Konventix\Admission\Support\TicketSeats;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Models\Brand;

/**
 * Turns an admission and its holder's badge settings into what the label
 * shows (#655, D-BDG-03, D-BDG-09). Everything comes from Admission's own
 * read models (ADR-0004): the holder's `Person`, the registration summary's
 * ticket type, the seat the ticket itself shows.
 *
 * **The QR target is built from the brand's host, not from Community.**
 * Admission must not import Community (ADR-0004), and `/u/{username}` is a
 * fixed public path of the profile page (ADR-0051/0052), so the URL is the
 * brand's origin (`BrandUrl`) plus that path. A brand without a host has no
 * QR.
 *
 * The ticket type of a crew admission (a role, no registration, D-STF-01) is
 * its role and is always shown (D-BDG-09). The words (seat) are the holder's
 * own language.
 */
final class BadgeFieldsResolver
{
    public function __construct(
        private readonly TicketSeats $seats,
        private readonly BrandUrl $brandUrl,
        private readonly LocaleResolver $localeResolver,
        private readonly Locales $locales,
        private readonly BadgePolicy $policy,
    ) {}

    /**
     * What the holder chose, or the defaults when they never did or the
     * holder has changed since (settings reset with the holder).
     */
    public function selectionFor(Admission $admission): BadgeFieldSelection
    {
        $setting = BadgeSetting::withoutBrandScope()->where('admission_id', $admission->id)->first();

        $config = $this->policy->fieldConfig($admission->brand_id, $admission->event_id);

        return $this->constrain(
            $admission,
            $setting !== null && $setting->holder_user_id === $admission->holder_user_id
                ? BadgeFieldSelection::fromArray($setting->fields)
                : $config->initial(),
        );
    }

    /**
     * A choice clamped to the organiser's rules (#759, D-BDG-20): "always" is
     * on, "never" is off, "choice" is the holder's. A crew admission always
     * shows its role, whatever the ticket type field says (D-BDG-22).
     */
    public function constrain(Admission $admission, BadgeFieldSelection $chosen): BadgeFieldSelection
    {
        $selection = $this->policy->fieldConfig($admission->brand_id, $admission->event_id)->constrain($chosen);

        return $this->isCrew($admission) ? $selection->withTicketTypeForced() : $selection;
    }

    /**
     * How each field is offered to the holder (always, choice, never); the
     * QR is listed only when it is a field of its own.
     *
     * @return array{modes: array<string, string>, qrOwn: bool}
     */
    public function modesFor(Admission $admission): array
    {
        $config = $this->policy->fieldConfig($admission->brand_id, $admission->event_id);

        return [
            'modes' => array_map(static fn (array $field): string => $field['mode'], $config->fields),
            'qrOwn' => $config->qrOwn,
        ];
    }

    public function isCrew(Admission $admission): bool
    {
        return $admission->registration_id === null;
    }

    /**
     * What a station's job prints: a test job's stored sample, otherwise the
     * admission's current fields (resolved at fetch and render time, so a
     * change the holder made before the visitor arrives is honoured).
     */
    public function forJob(LabelJob $job): BadgeFields
    {
        if ($job->admission_id === null) {
            return BadgeFields::fromArray($job->test_fields ?? []);
        }

        $admission = Admission::withoutBrandScope()
            ->where('brand_id', $job->brand_id)
            ->whereKey($job->admission_id)
            ->first();

        return $admission === null ? new BadgeFields : $this->resolve($admission);
    }

    public function resolve(Admission $admission, ?BadgeFieldSelection $selection = null): BadgeFields
    {
        $selection = $selection === null ? $this->selectionFor($admission) : $this->constrain($admission, $selection);
        $person = $admission->holder_user_id === null ? null : Person::query()->find($admission->holder_user_id);

        // An erased holder (GDPR) has nothing personal to print: no name, no
        // handle, no social handles, no QR. The ticket facts stay.
        if ($person?->isErased()) {
            $person = null;
        }

        $username = $person?->username;
        $locale = $this->localeResolver->forUserId($admission->holder_user_id ?? $admission->buyer_user_id, $admission->brand_id);

        return $this->locales->within($locale, function () use ($admission, $selection, $person, $username): BadgeFields {
            $seat = $selection->seat ? $this->seatOf($admission) : null;

            return new BadgeFields(
                username: $selection->username && $username !== null && $username !== '' ? $username : null,
                name: $selection->name ? ($person?->display_name ?: null) : null,
                seat: $seat,
                seatLine: $seat === null ? null : (str_contains($seat, ',') || str_contains($seat, '–') ? $seat : (string) __('Seat :seat', ['seat' => $seat])),
                ticketType: $selection->ticketType ? $this->ticketTypeOf($admission) : null,
                socialHandles: $selection->socialHandles ? $this->handlesOf($person) : [],
                // The QR points at the profile. Until the organiser makes it a
                // field of its own it follows the Username switch (D-BDG-03);
                // then it follows its own (D-BDG-21). Either way it needs a
                // username.
                qrUrl: $selection->qr ? $this->qrUrlFor($admission->brand_id, $username) : null,
            );
        });
    }

    public function ticketTypeOf(Admission $admission): ?string
    {
        $name = null;

        if ($admission->registration_id !== null) {
            $name = RegistrationSummary::withoutBrandScope()
                ->where('brand_id', $admission->brand_id)
                ->where('registration_id', $admission->registration_id)
                ->value('type_name');
        }

        $label = $name ?? str_replace('_', ' ', $admission->role);

        return $label === '' ? null : $label;
    }

    private function seatOf(Admission $admission): ?string
    {
        $fact = $this->seats->facts([$admission])[$admission->id] ?? null;

        return $fact === null ? null : SeatWording::of($fact['rowLabel'], $fact['placeLabel']);
    }

    /**
     * @return list<array{network: string, handle: string}>
     */
    private function handlesOf(?Person $person): array
    {
        if ($person === null) {
            return [];
        }

        $handles = [];

        foreach ($person->social_links ?? [] as $network => $handle) {
            if ($handle !== '') {
                $handles[] = ['network' => (string) $network, 'handle' => $handle];
            }
        }

        return $handles;
    }

    /**
     * The profile `/u/{username}` on the brand's host; null without a
     * username or a host. The caller decides whether the holder's Username
     * switch allows it (`resolve()` only asks when it is on).
     */
    public function qrUrlFor(string $brandId, ?string $username): ?string
    {
        if ($username === null || $username === '') {
            return null;
        }

        $brand = Brand::query()->find($brandId);
        $base = $brand === null ? null : $this->brandUrl->baseFor($brand);

        return $base === null ? null : rtrim($base, '/').'/u/'.rawurlencode($username);
    }
}
