<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Operations;

use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Compliance\Actions\ApproveConsentWithdrawal;
use Konventix\Compliance\Actions\BindPolicy;
use Konventix\Compliance\Actions\CreatePolicy;
use Konventix\Compliance\Actions\CreateRetentionRule;
use Konventix\Compliance\Actions\DraftPolicyVersion;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Actions\OpenSubjectRequest;
use Konventix\Compliance\Actions\PublishPolicyVersion;
use Konventix\Compliance\Actions\RefuseSubjectRequest;
use Konventix\Compliance\Actions\WithdrawConsent;
use Konventix\Compliance\Data\PolicyData;
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Identity\Models\User;
use Konventix\Registration\Listeners\PruneEntryConditionAssertions;

/**
 * Compliance on the demo brand (STORY.md "Brand-wide"): four policies with
 * their versions (one superseded, one draft), the consents people gave, a
 * withdrawal on each of the two paths, bindings of texts to events, the
 * brand's retention rules and data requests in different states.
 *
 * Only the demo brand's own rows and showcase accounts. The operator's legal
 * texts (`terms`, `withdrawal`, `privacy` of `OperatorLegalTextsSeeder`) are
 * never touched: the brand publishes texts of its own under the same slugs,
 * which is how a brand shadows the operator's (GitLab #76), and the operator
 * keeps its placeholders. Runs last (`finish()`) so that a text bound to an
 * event or a required version cannot stand in the way of the registrations
 * and orders the earlier slices place through the production Actions.
 *
 * Data requests, and what the showcase leaves undone on purpose:
 *
 * - Anna's export runs for real (`AssembleSubjectExport` on the sync queue)
 *   and ends `fulfilled` with a downloadable archive.
 * - The other requests are opened with the queue switched to `null`: the
 *   fan-out job is dropped, so they stay `received` with every module's
 *   response `pending`, as a request the operator has not started yet. A
 *   deletion that ran would anonymise a showcase account for good, change its
 *   address, and make the foundation's next run create that member again.
 * - A refused request is opened the same way and then refused with a ground.
 */
final class OperationsCompliance
{
    /** The member whose deletion request stays open: member 149. */
    public const int DELETION_MEMBER = 149;

    /** The member who asked for a correction of their name: member 017. */
    public const int RECTIFICATION_MEMBER = 17;

    /** Withdraws the photo consent on her own (basis `consent`): member 005. */
    public const int PHOTO_WITHDRAWAL_MEMBER = 5;

    /** Asks to withdraw the terms (basis `contract`, the operator decides): member 003. */
    public const int TERMS_WITHDRAWAL_PENDING_MEMBER = 3;

    /** Asked to withdraw the terms and the operator agreed: member 004. */
    public const int TERMS_WITHDRAWAL_APPROVED_MEMBER = 4;

    public const string DISCLAIMER = "\n\n*Beispieltext der Konventix-Demo, kein Rechtstext und keine Rechtsberatung.*";

    public function finish(ShowcaseContext $context): void
    {
        $policies = $this->policies($context);

        $this->consents($context, $policies);
        $this->withdrawals($context, $policies);
        $this->bindings($context, $policies);
        $this->retention($context);
        $this->requests($context);
    }

    /**
     * @return array<string, Policy> by slug
     */
    private function policies(ShowcaseContext $context): array
    {
        $brandId = (string) $context->brand()->getKey();
        $now = $context->clock()->realNow();
        $policies = [];

        foreach ($this->policyDefinitions() as $definition) {
            /** @var Policy|null $policy */
            $policy = Policy::query()->where('slug', $definition['slug'])->first();

            if ($policy === null) {
                /** @var Policy $policy */
                $policy = $context->clock()->at(
                    $now->subDays($definition['versions'][0]['daysAgo'] ?? 0),
                    fn (): mixed => $context->as('compliance')->dispatch(
                        CreatePolicy::class,
                        $brandId,
                        new PolicyData(name: $definition['name'], slug: $definition['slug']),
                    ),
                );
            }

            foreach ($definition['versions'] as $version) {
                $this->version($context, $policy, $version, $now);
            }

            $policies[$definition['slug']] = $policy;
        }

        return $policies;
    }

    /**
     * @param  array{version: string, daysAgo: int|null, requiresConsent: bool, basis: string, content: string}  $definition
     */
    private function version(ShowcaseContext $context, Policy $policy, array $definition, CarbonImmutable $now): void
    {
        $exists = PolicyVersion::query()
            ->where('policy_id', $policy->getKey())
            ->where('version', $definition['version'])
            ->exists();

        if ($exists) {
            return;
        }

        $at = $definition['daysAgo'] === null ? $now->subDays(2) : $now->subDays($definition['daysAgo']);
        $effective = $definition['daysAgo'] === null ? null : $at->toIso8601String();

        $context->clock()->at($at, function () use ($context, $policy, $definition, $at, $effective): void {
            $version = $context->as('compliance')->dispatch(DraftPolicyVersion::class, $policy, new PolicyVersionData(
                version: $definition['version'],
                content: $definition['content'].self::DISCLAIMER,
                requiresConsent: $definition['requiresConsent'],
                lawfulBasis: $definition['basis'],
                effectiveAt: $effective,
            ));

            // A draft stays a draft: no publication, so it asks nobody.
            if ($definition['daysAgo'] !== null) {
                $context->as('compliance')->dispatch(PublishPolicyVersion::class, $version, $at);
            }
        });
    }

    /**
     * Who agreed to what, at the moment they could have: the first twenty
     * members to the first terms, everyone with a log-in and sixty members
     * to the current ones, a handful to the photo consent.
     *
     * @param  array<string, Policy>  $policies
     */
    private function consents(ShowcaseContext $context, array $policies): void
    {
        $members = $context->members();
        $personas = array_map(fn (Persona $persona): User => $context->persona($persona), Persona::cases());

        $terms = $policies['terms'] ?? null;
        $photo = $policies['photo-consent'] ?? null;

        $this->grantAll($context, $terms, 'v1.0', $members->take(24)->values()->all(), 'signup', 0);
        $this->grantAll($context, $terms, 'v2.0', [...$personas, ...$members->take(60)->values()->all()], 'login', 1);
        $this->grantAll($context, $photo, 'v1.0', [
            $context->persona(Persona::Anna),
            $context->persona(Persona::Ben),
            $context->persona(Persona::Clara),
            $context->persona(Persona::David),
            ...$members->take(10)->values()->all(),
        ], 'privacy_settings', 2);
    }

    /**
     * @param  array<int, User>  $subjects
     */
    private function grantAll(ShowcaseContext $context, ?Policy $policy, string $label, array $subjects, string $captureContext, int $spread): void
    {
        if ($policy === null) {
            return;
        }

        /** @var PolicyVersion|null $version */
        $version = PolicyVersion::query()->where('policy_id', $policy->getKey())->where('version', $label)->first();

        if ($version === null || $version->published_at === null) {
            return;
        }

        foreach ($subjects as $index => $subject) {
            // Any row counts, a withdrawn one too: granting again after a
            // withdrawal is a new agreement, and a re-run must not make one.
            if (Consent::query()->where('subject_id', $subject->getKey())->where('policy_version_id', $version->getKey())->exists()) {
                continue;
            }

            // A person agrees after the text was published and after they
            // joined, spread over the first weeks so the curve is not a spike.
            $zone = (string) config('app.timezone', 'UTC');
            $joined = CarbonImmutable::instance($subject->created_at ?? $version->published_at)->setTimezone($zone);
            $published = CarbonImmutable::instance($version->published_at)->setTimezone($zone);
            $grantedAt = $joined->greaterThan($published)
                ? $joined->addHour()
                : $published->addDays(($index * (1 + $spread)) % 21)->addHours(($index * 7) % 23)->addMinutes(5 + $index % 55);

            $context->clock()->at($grantedAt, fn (): mixed => $context->as('compliance')->dispatch(
                GrantConsent::class,
                (string) $subject->getKey(),
                $version,
                $joined->greaterThan($published) ? 'signup' : $captureContext,
                $grantedAt,
            ));
        }
    }

    /**
     * A withdrawal on each of the two paths (ADR-0050 §7/§8): the photo
     * consent rests on consent and is withdrawn at once, the terms rest on the
     * contract, so leaving them is a request the operator decides — one is
     * still open, one was approved.
     *
     * @param  array<string, Policy>  $policies
     */
    private function withdrawals(ShowcaseContext $context, array $policies): void
    {
        $now = $context->clock()->realNow();

        $this->withdraw($context, $policies['photo-consent'] ?? null, 'v1.0', self::PHOTO_WITHDRAWAL_MEMBER, $now->subDays(8));

        $this->withdraw($context, $policies['terms'] ?? null, 'v2.0', self::TERMS_WITHDRAWAL_PENDING_MEMBER, $now->subDays(6));

        $request = $this->withdraw($context, $policies['terms'] ?? null, 'v2.0', self::TERMS_WITHDRAWAL_APPROVED_MEMBER, $now->subDays(7));

        if ($request instanceof DataSubjectRequest) {
            $context->clock()->at($now->subDays(5), fn (): mixed => $context->as('compliance')->dispatch(ApproveConsentWithdrawal::class, $request));
        }
    }

    private function withdraw(ShowcaseContext $context, ?Policy $policy, string $label, int $memberNumber, CarbonImmutable $at): Consent|DataSubjectRequest|null
    {
        /** @var User|null $member */
        $member = $context->members()->get($memberNumber - 1);

        if ($policy === null || $member === null) {
            return null;
        }

        $version = PolicyVersion::query()->where('policy_id', $policy->getKey())->where('version', $label)->first();
        $consent = $version === null ? null : Consent::query()
            ->where('subject_id', $member->getKey())
            ->where('policy_version_id', $version->getKey())
            ->first();

        // Withdrawn already, or never agreed: nothing to withdraw, and a
        // re-run must not open a second request.
        if ($consent === null || $consent->isWithdrawn()) {
            return null;
        }

        $open = DataSubjectRequest::query()->where('consent_id', $consent->getKey())->first();

        if ($open !== null) {
            return null;
        }

        /** @var Consent|DataSubjectRequest */
        return $context->clock()->at($at, fn (): mixed => $context->as('compliance')->dispatch(WithdrawConsent::class, $consent));
    }

    /**
     * What the house rules govern, and where the photographers are: texts
     * bound to events are asked and shown where the event is sold, not at
     * signup.
     *
     * @param  array<string, Policy>  $policies
     */
    private function bindings(ShowcaseContext $context, array $policies): void
    {
        $brandId = (string) $context->brand()->getKey();
        $bindings = [
            'house-rules' => [ShowcaseStage::Presale, ShowcaseStage::Live],
            'photo-consent' => [ShowcaseStage::Live, ShowcaseStage::Concluded],
        ];

        foreach ($bindings as $slug => $stages) {
            $policy = $policies[$slug] ?? null;

            if ($policy === null) {
                continue;
            }

            foreach ($stages as $stage) {
                $event = $context->event($stage);

                if ($event === null) {
                    continue;
                }

                $context->as('compliance')->dispatch(BindPolicy::class, $policy, PolicyBindingKind::Event, (string) $event->getKey(), $brandId, null);
            }
        }
    }

    /**
     * The brand's own retention rules. The operator already keeps the two
     * record-age rules every brand inherits (audit trail 36 months, delivery
     * log 12 months, D-CPL-01, seeded by the migration); a brand rule of the
     * same category would only repeat them. What a brand adds is the clock
     * that starts when an event ends: the entry-condition declarations of an
     * event go a year after it, so the edition that ended four months ago is
     * running down and the one from two years ago has elapsed, and neither
     * deletes anything a showcase screen shows. The second rule is switched
     * off on purpose (an inactive rule is a state the screen must show) and
     * names a category no module consumes yet.
     */
    private function retention(ShowcaseContext $context): void
    {
        $brandId = (string) $context->brand()->getKey();
        $rules = [
            [PruneEntryConditionAssertions::CATEGORY, 12, RetentionClockStart::EventConcluded, 'Bestätigungen zu Teilnahmebedingungen (zum Beispiel das Mindestalter) werden ein Jahr nach dem Ende der Veranstaltung gelöscht.', true],
            ['registration.registrant-details', 24, RetentionClockStart::EventConcluded, 'Angaben der Teilnehmenden könnten zwei Jahre nach dem Ende der Veranstaltung entfernt werden. Noch nicht aktiv, weil kein Modul diese Kategorie verarbeitet.', false],
        ];

        foreach ($rules as [$category, $months, $clock, $description, $active]) {
            $exists = RetentionRule::query()
                ->where('brand_id', $brandId)
                ->where('data_category', $category)
                ->exists();

            if ($exists) {
                continue;
            }

            $context->as('compliance')->dispatch(CreateRetentionRule::class, [
                'brand_id' => $brandId,
                'data_category' => $category,
                'retention_months' => $months,
                'clock_start' => $clock,
                'description' => $description,
                'active' => $active,
            ]);
        }
    }

    /**
     * Data requests of showcase accounts in different states, filed on the
     * demo brand. See the class docblock for which stay open and why.
     */
    private function requests(ShowcaseContext $context): void
    {
        $brandId = (string) $context->brand()->getKey();
        $now = $context->clock()->realNow();

        /** @var User|null $deletion */
        $deletion = $context->members()->get(self::DELETION_MEMBER - 1);
        /** @var User|null $rectification */
        $rectification = $context->members()->get(self::RECTIFICATION_MEMBER - 1);

        // Anna's export: done, with the archive an operator or Anna can download.
        $anna = $context->persona(Persona::Anna);

        if (! $this->hasRequest($anna, DataSubjectRequestType::Export)) {
            $context->clock()->real(fn (): mixed => $context->as('compliance')->dispatch(
                OpenSubjectRequest::class,
                SubjectRef::forUser((string) $anna->getKey()),
                DataSubjectRequestType::Export,
                null,
                $brandId,
            ));
        }

        // Emil asked for his data and could not be identified: refused with a ground.
        $emil = $context->persona(Persona::Emil);

        if (! $this->hasRequest($emil, DataSubjectRequestType::Export)) {
            $refused = $this->openUnstarted($context, $now->subDays(20), SubjectRef::forUser((string) $emil->getKey()), DataSubjectRequestType::Export, null);

            $context->clock()->at($now->subDays(18), fn (): mixed => $context->as('compliance')->dispatch(RefuseSubjectRequest::class, $refused, 'identity-not-verified'));
        }

        // Ben's export, a deletion and a correction: received, nothing started.
        $ben = $context->persona(Persona::Ben);

        if (! $this->hasRequest($ben, DataSubjectRequestType::Export)) {
            $this->openUnstarted($context, $now->subDays(5), SubjectRef::forUser((string) $ben->getKey()), DataSubjectRequestType::Export, null);
        }

        if ($deletion !== null && ! $this->hasRequest($deletion, DataSubjectRequestType::Deletion)) {
            $this->openUnstarted($context, $now->subDays(3), SubjectRef::forUser((string) $deletion->getKey()), DataSubjectRequestType::Deletion, DeletionMode::Anonymize);
        }

        if ($rectification !== null && ! $this->hasRequest($rectification, DataSubjectRequestType::Rectification)) {
            $this->openUnstarted($context, $now->subDays(2), SubjectRef::forUser((string) $rectification->getKey()), DataSubjectRequestType::Rectification, null);
        }
    }

    /**
     * Opens a request with the queue switched off: the fan-out job
     * (`AssembleSubjectExport`, `RunSubjectDeletion`) is dropped, the request
     * stays `received` and every module's response `pending`.
     */
    private function openUnstarted(ShowcaseContext $context, CarbonImmutable $at, SubjectRef $subject, DataSubjectRequestType $type, ?DeletionMode $mode): DataSubjectRequest
    {
        /** @var DataSubjectRequest */
        return $this->withoutQueue(fn (): mixed => $context->clock()->at($at, fn (): mixed => $context->as('compliance')->dispatch(
            OpenSubjectRequest::class,
            $subject,
            $type,
            $mode,
            (string) $context->brand()->getKey(),
        )));
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withoutQueue(Closure $callback): mixed
    {
        $previous = config('queue.default');
        config(['queue.default' => 'null']);

        try {
            return $callback();
        } finally {
            config(['queue.default' => $previous]);
        }
    }

    private function hasRequest(User $subject, DataSubjectRequestType $type): bool
    {
        return DataSubjectRequest::query()
            ->where('subject_id', $subject->getKey())
            ->where('type', $type)
            ->exists();
    }

    /**
     * @return list<array{slug: string, name: string, versions: list<array{version: string, daysAgo: int|null, requiresConsent: bool, basis: string, content: string}>}>
     */
    private function policyDefinitions(): array
    {
        return [
            [
                'slug' => 'terms',
                'name' => 'Teilnahmebedingungen',
                'versions' => [
                    [
                        'version' => 'v1.0',
                        'daysAgo' => 880,
                        'requiresConsent' => true,
                        'basis' => 'contract',
                        'content' => "# Teilnahmebedingungen\n\n## 1. Geltungsbereich\n\nDiese Bedingungen gelten für alle Veranstaltungen von Konventix Demo e. V. Mit der Anmeldung erkennst du sie an.\n\n## 2. Anmeldung und Tickets\n\nTickets sind personengebunden. Du erhältst sie nach Zahlungseingang als QR-Code. Eine Weitergabe an Dritte ist nur über die Ticketverwaltung möglich.\n\n## 3. Verhalten vor Ort\n\nDie Hausordnung der Halle ist verbindlich. Unser Orga-Team darf Personen bei Verstößen des Geländes verweisen.\n\n## 4. Haftung\n\nFür mitgebrachte Geräte übernimmt der Verein keine Haftung, soweit der Schaden nicht auf Vorsatz oder grober Fahrlässigkeit beruht.",
                    ],
                    [
                        'version' => 'v2.0',
                        'daysAgo' => 150,
                        'requiresConsent' => true,
                        'basis' => 'contract',
                        'content' => "# Teilnahmebedingungen\n\n## 1. Geltungsbereich\n\nDiese Bedingungen gelten für alle Veranstaltungen von Konventix Demo e. V. Mit der Anmeldung erkennst du sie an.\n\n## 2. Anmeldung und Tickets\n\nTickets sind personengebunden. Du erhältst sie nach Zahlungseingang als QR-Code. Eine Weitergabe an Dritte ist nur über die Ticketverwaltung möglich. Reihentickets berechtigen mehrere Personen zu nebeneinanderliegenden Plätzen; jede Person erhält einen eigenen Einladungslink.\n\n## 3. Verhalten vor Ort\n\nDie Hausordnung der Halle ist verbindlich. Unser Orga-Team darf Personen bei Verstößen des Geländes verweisen; ein Anspruch auf Erstattung besteht dann nicht.\n\n## 4. Altersgrenzen\n\nFür einzelne Veranstaltungen gilt ein Mindestalter. Es wird bei der Anmeldung bestätigt und am Einlass stichprobenartig geprüft.\n\n## 5. Haftung\n\nFür mitgebrachte Geräte übernimmt der Verein keine Haftung, soweit der Schaden nicht auf Vorsatz oder grober Fahrlässigkeit beruht.",
                    ],
                    [
                        'version' => 'v3.0',
                        'daysAgo' => null,
                        'requiresConsent' => true,
                        'basis' => 'contract',
                        'content' => "# Teilnahmebedingungen (Entwurf)\n\n## Neu in dieser Fassung\n\n- Tickets können bis 48 Stunden vor Beginn kostenfrei auf eine andere Person übertragen werden.\n- Die Hausordnung wird als eigener Text geführt und bei der Anmeldung zur Kenntnis gegeben.\n\n*Dieser Entwurf ist noch nicht veröffentlicht und fragt niemanden um Zustimmung.*",
                    ],
                ],
            ],
            [
                'slug' => 'privacy',
                'name' => 'Datenschutzerklärung',
                'versions' => [
                    [
                        'version' => 'v1.0',
                        'daysAgo' => 700,
                        'requiresConsent' => false,
                        'basis' => 'legitimate_interest',
                        'content' => "# Datenschutzerklärung\n\n## Verantwortlich\n\nKonventix Demo e. V., Hafenstraße 12, 18439 Stralsund.\n\n## Welche Daten wir verarbeiten\n\nName, E-Mail-Adresse und die Angaben deiner Anmeldung, damit wir dir Tickets, Sitzplätze und Turnierteilnahmen zuordnen können. Beim Einlass wird der Zeitpunkt deines Check-ins gespeichert.\n\n## Wie lange\n\nDaten zu einer Veranstaltung löschen wir nach den Fristen, die im Aufbewahrungskonzept des Vereins stehen. Rechnungen bewahren wir gesetzlich zehn Jahre auf.",
                    ],
                    [
                        'version' => 'v1.1',
                        'daysAgo' => 120,
                        'requiresConsent' => false,
                        'basis' => 'legitimate_interest',
                        'content' => "# Datenschutzerklärung\n\n## Verantwortlich\n\nKonventix Demo e. V., Hafenstraße 12, 18439 Stralsund.\n\n## Welche Daten wir verarbeiten\n\nName, E-Mail-Adresse und die Angaben deiner Anmeldung, damit wir dir Tickets, Sitzplätze und Turnierteilnahmen zuordnen können. Beim Einlass wird der Zeitpunkt deines Check-ins gespeichert. Wenn du deine Daten öffentlich zeigst (Profil, Platzname im Saalplan), kannst du das jederzeit in deinen Einstellungen widerrufen.\n\n## Wie lange\n\nDaten zu einer Veranstaltung löschen wir nach den Fristen, die im Aufbewahrungskonzept des Vereins stehen. Rechnungen bewahren wir gesetzlich zehn Jahre auf.\n\n## Deine Rechte\n\nDu kannst Auskunft, Berichtigung und Löschung verlangen. Die Anfrage stellst du in deinen Datenschutz-Einstellungen.",
                    ],
                ],
            ],
            [
                'slug' => 'house-rules',
                'name' => 'Hausordnung',
                'versions' => [
                    [
                        'version' => 'v1.0',
                        'daysAgo' => 400,
                        'requiresConsent' => false,
                        'basis' => 'legitimate_interest',
                        'content' => "# Hausordnung\n\n- Rücksicht auf alle: Lautstärke am Platz in Zimmerlautstärke, Kopfhörer sind Pflicht.\n- Kein Alkohol für Personen unter 18, keine Getränke an den Rechnern.\n- Fluchtwege und Türen bleiben frei, Netzwerkkabel werden nur an den Rändern verlegt.\n- Eigene Mehrfachsteckdosen nur mit Prüfsiegel.\n- Rauchen ist in der gesamten Halle verboten.",
                    ],
                ],
            ],
            [
                'slug' => 'photo-consent',
                'name' => 'Foto- und Videoeinwilligung',
                'versions' => [
                    [
                        'version' => 'v1.0',
                        'daysAgo' => 500,
                        'requiresConsent' => true,
                        'basis' => 'consent',
                        'content' => "# Foto- und Videoeinwilligung\n\nWährend der Veranstaltung entstehen Fotos und Videos für die Galerie und die Berichterstattung des Vereins. Ich willige ein, dass Aufnahmen, auf denen ich erkennbar bin, dafür verwendet werden dürfen.\n\nDie Einwilligung ist freiwillig. Du kannst sie jederzeit in deinen Datenschutz-Einstellungen widerrufen; bereits veröffentlichte Aufnahmen nehmen wir dann aus der Galerie.",
                    ],
                ],
            ],
        ];
    }
}
