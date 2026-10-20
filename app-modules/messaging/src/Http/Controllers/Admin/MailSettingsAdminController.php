<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\SendTestMail;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Branding\BrandMailIdentityResolver;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Queries\MailSettingsBrandQuery;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: each brand's sender identity and transport (ADR-0028).
 * Route middleware already requires the admin host, auth and
 * `platform.access-admin`; the capability (`messaging.manage-sender-identity`)
 * is checked by the Queries it reads through (a route-bound brand is
 * re-found through `MailSettingsBrandQuery`: 403 without the capability,
 * 404 out of reach) and the Actions it dispatches (ADR-0015). A brand
 * without a row sends through the application's default mailer — that is a
 * legitimate state, shown as such rather than as an error.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class MailSettingsAdminController
{
    public function index(ConsoleScope $scope, ConsoleSelection $selection, ActionDispatcher $dispatcher): Response
    {
        // The Query first: it is the capability check, and its rows are already
        // narrowed to the brands of the console scope.
        $settings = $dispatcher->query(MailSettingsQuery::class)->get()->keyBy('brand_id');

        return Inertia::render('admin/mail-settings/Index', [
            // D-SEL-01: one record per brand, so the selection preselects (the
            // selected brand's row comes first) instead of filtering.
            'selectedBrandId' => $selection->brandId(),
            'brands' => $selection->selectedFirst($scope->brands())
                ->map(function (Brand $brand) use ($settings): array {
                    /** @var BrandMailSettings|null $row */
                    $row = $settings->get((string) $brand->getKey());

                    return [
                        'id' => (string) $brand->getKey(),
                        'name' => $brand->name,
                        'fromName' => $row?->from_name,
                        'fromAddress' => $row?->from_address,
                        'timezone' => $row?->timezone,
                        'customTransport' => $row?->transport !== null,
                        'mailQuotaPerHour' => $row?->mail_quota_per_hour,
                        'mailQuotaPerDay' => $row?->mail_quota_per_day,
                    ];
                })
                ->values()
                ->all(),
            'quotaDefaults' => $this->quotaDefaults(),
        ]);
    }

    /**
     * The configured sending quota (Task 14), shown as the placeholder of
     * a blank override and as the index's fallback.
     *
     * @return array{perHour: int, perDay: int}
     */
    private function quotaDefaults(): array
    {
        return [
            'perHour' => (int) config('messaging.mail_quota.per_hour'),
            'perDay' => (int) config('messaging.mail_quota.per_day'),
        ];
    }

    public function edit(Brand $brand, BrandMailIdentityResolver $identity, ActionDispatcher $dispatcher): Response
    {
        $brand = $this->brand($dispatcher, $brand);

        /** @var BrandMailSettings|null $settings */
        $settings = $dispatcher->query(MailSettingsQuery::class)->where('brand_id', $brand->getKey())->first();

        $transport = $settings?->transport;

        return Inertia::render('admin/mail-settings/Edit', [
            'brand' => [
                'id' => (string) $brand->getKey(),
                'name' => $brand->name,
            ],
            // "How your mail looks" (ADR-0048 point 4): the same identity a
            // real send resolves, so the preview never lies about it.
            'identity' => $identity->for((string) $brand->getKey())->toArray(),
            'settings' => [
                'fromName' => $settings->from_name ?? '',
                'fromAddress' => $settings->from_address ?? '',
                'replyTo' => $settings?->reply_to,
                'timezone' => $settings?->timezone,
                'useCustomTransport' => $transport !== null,
                'smtpHost' => $transport['host'] ?? null,
                'smtpPort' => $transport['port'] ?? null,
                'smtpUsername' => $transport['username'] ?? null,
                'smtpScheme' => $transport['scheme'] ?? null,
                // The secret itself never travels back to the browser.
                'hasSmtpPassword' => ($transport['password'] ?? null) !== null,
                'mailQuotaPerHour' => $settings?->mail_quota_per_hour,
                'mailQuotaPerDay' => $settings?->mail_quota_per_day,
            ],
            'quotaDefaults' => $this->quotaDefaults(),
        ]);
    }

    public function update(Request $request, Brand $brand, ActionDispatcher $dispatcher): RedirectResponse
    {
        // Capability (403), then brand visibility (404), then validation (422):
        // the brand Query asks the capability and re-finds the brand.
        $brand = $this->brand($dispatcher, $brand);

        // Validated only after the brand check: a data parameter would be
        // validated first, and a sibling brand would answer a validation
        // redirect instead of 404 — an existence oracle (#370).
        $data = MailSettingsData::validateAndCreate($request->all());

        $dispatcher->dispatch(UpdateBrandMailSettings::class, (string) $brand->getKey(), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mail settings saved.')]);

        return to_route('admin.mail-settings.edit', $brand);
    }

    /**
     * "Send test mail to me" (Task 8): addressed to the signed-in operator's
     * own account email — never an Identity import, `$request->user()` is
     * the guard's own authenticatable. The dispatcher answers a brand outside
     * the console scope with a 404 and a missing capability with a 403.
     */
    public function test(Brand $brand, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $email = (string) $request->user()->email;

        $dispatcher->dispatch(SendTestMail::class, $brand, $email);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Test mail queued to :email.', ['email' => $email])]);

        return back();
    }

    /**
     * The route-bound brand re-found through the console scope: 403 without
     * the capability, 404 out of reach (#163, #370, #560).
     */
    private function brand(ActionDispatcher $dispatcher, Brand $brand): Brand
    {
        return $dispatcher->query(MailSettingsBrandQuery::class)->whereKey($brand->getKey())->firstOrFail();
    }
}
