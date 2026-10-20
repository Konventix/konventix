<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Identity\Actions\UnlinkSocialIdentity;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Data\LinkedAccountData;
use Konventix\Identity\Data\ProviderOfferData;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Social\SocialProviderRegistry;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;

/**
 * The ways into this account that are not an email and a password.
 *
 * Linking happens through the ordinary social callback (a signed-in person
 * reaching it links rather than signs in), so this controller only shows the
 * state and removes entries. Which providers appear is #533's link switch for
 * the request's brand, plus every provider the account has already linked.
 */
class LinkedAccountController
{
    public function __construct(private readonly SocialProviderRegistry $registry) {}

    public function edit(Request $request, SocialProviderSettings $settings, BrandContext $brands): Response
    {
        /** @var User $user */
        $user = $request->user();

        /** @var Collection<string, SocialIdentity> $identities */
        $identities = $user->socialIdentities()->get()->keyBy('provider');

        // #533 rule 3: what may be linked here is the brand's link switch.
        $linkable = array_map(
            static fn (ProviderOfferData $offer): string => $offer->provider,
            array_filter($settings->offered($brands->id()), static fn (ProviderOfferData $offer): bool => $offer->link),
        );

        $accounts = [];

        foreach ($this->registry->all() as $provider) {
            $identity = $identities->get($provider->key());
            $canLink = in_array($provider->key(), $linkable, true);

            // Neither linked nor linkable: not this page's business. A linked
            // identity stays listed whatever the switch says, so it can be
            // removed.
            if ($identity === null && ! $canLink) {
                continue;
            }

            $accounts[] = LinkedAccountData::ofProvider(
                $provider,
                $identity,
                canUnlink: $this->canUnlink($user, $identities, $provider->key()),
                canLink: $canLink,
            );
        }

        return Inertia::render('settings/LinkedAccounts', [
            'accounts' => $accounts,
            // Drives the explanation next to a disabled unlink button: the
            // account has no password to fall back on.
            'hasPassword' => $user->hasPassword(),
        ]);
    }

    public function destroy(Request $request, string $provider, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Throws ValidationException when this is the last way in; the guard
        // lives in the Action so it holds for every caller, not just this one.
        $dispatcher->dispatch(UnlinkSocialIdentity::class, $user, $provider);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account unlinked.')]);

        return back();
    }

    /**
     * Mirrors `UnlinkSocialIdentity`'s guard so the button is disabled rather
     * than failing on submit. The Action stays authoritative — this is the
     * same question asked early, not a second implementation of the rule.
     *
     * @param  Collection<string, SocialIdentity>  $identities
     */
    private function canUnlink(User $user, Collection $identities, string $provider): bool
    {
        if ($user->hasPassword()) {
            return true;
        }

        return $identities->keys()
            ->reject(fn (string $key): bool => $key === $provider || $key === OidcIdentity::PROVIDER)
            ->isNotEmpty();
    }
}
