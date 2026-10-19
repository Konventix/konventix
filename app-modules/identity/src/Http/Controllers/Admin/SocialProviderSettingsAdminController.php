<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Identity\Actions\SaveSocialProviderSettings;
use Konventix\Identity\Data\SaveSocialProviderSettingsData;
use Konventix\Identity\Data\SocialProviderSettingsCardData;
use Konventix\Identity\Queries\SocialProviderSettingsQuery;
use Konventix\Identity\Social\ProviderOnlyAccounts;
use Konventix\Identity\Social\SocialCallbackUrls;
use Konventix\Identity\Social\SocialProvider;
use Konventix\Identity\Social\SocialProviderRegistry;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Operator console: Sign-in providers (#533, ADR-0082). One card per
 * registered provider; each card saves its own provider.
 *
 * Dispatcher-only (ADR-0015): the page asks `SocialProviderSettingsQuery`
 * first, so anyone without the operator-only capability — every brand role —
 * gets 403 before anything else. A save validates its Data, then the Query
 * checks the capability, then an unknown provider answers 404, then
 * `SaveSocialProviderSettings` writes.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class SocialProviderSettingsAdminController
{
    public function edit(
        ActionDispatcher $dispatcher,
        SocialProviderRegistry $registry,
        SocialProviderSettings $settings,
        ProviderOnlyAccounts $providerOnlyAccounts,
        SocialCallbackUrls $callbackUrls,
    ): Response {
        $dispatcher->query(SocialProviderSettingsQuery::class);

        return Inertia::render('admin/settings/SignIn', [
            'providers' => array_map(
                static fn (SocialProvider $provider): SocialProviderSettingsCardData => SocialProviderSettingsCardData::ofProvider(
                    $provider,
                    $settings,
                    $providerOnlyAccounts->count($provider->key()),
                    $callbackUrls->for($provider),
                ),
                $registry->all(),
            ),
        ]);
    }

    public function update(string $provider, SaveSocialProviderSettingsData $data, ActionDispatcher $dispatcher, SocialProviderRegistry $registry): RedirectResponse
    {
        $dispatcher->query(SocialProviderSettingsQuery::class);

        if (! $registry->has($provider)) {
            throw new NotFoundHttpException;
        }

        $dispatcher->dispatch(SaveSocialProviderSettings::class, $provider, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':provider sign-in settings saved.', ['provider' => $registry->get($provider)->label()])]);

        return to_route('admin.settings.sign-in.edit');
    }
}
