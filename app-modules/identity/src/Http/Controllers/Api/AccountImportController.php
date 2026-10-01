<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Identity\Actions\Imports\AssignImportedAccountRoles;
use Konventix\Identity\Actions\Imports\ImportAccount;
use Konventix\Identity\Actions\Imports\LinkImportedSocialIdentity;
use Konventix\Identity\Data\Imports\ImportAccountData;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\ImportedAccountsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Imports\BatchRunner;
use Throwable;

/**
 * PUT .../roles is additive: it grants the listed roles and never revokes any.
 */
final class AccountImportController
{
    #[Endpoint(summary: 'Import accounts, one result per item', errors: ['validation_failed', 'http_422'], request: ImportAccountData::class, items: true, query: ['source' => 'string!'])]
    #[Returns(batch: true)]
    public function store(Request $request, BatchRunner $batches, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $source = $this->source($request);

        return $batches->respond($batches->run(
            (array) $request->input('items', []),
            fn (array $item, int $index) => $dispatcher->dispatch(
                ImportAccount::class, $brand, $source, ImportAccountData::validateAndCreate($item), $index,
            ),
            // An unparseable time is the item's own validation failure, not a crash.
            function (array $item): ?CarbonImmutable {
                try {
                    return isset($item['createdAt']) ? min(CarbonImmutable::parse((string) $item['createdAt']), CarbonImmutable::now()) : null;
                } catch (Throwable) {
                    return null;
                }
            },
        ));
    }

    #[Endpoint(summary: 'Link a social identity to an imported account', errors: ['validation_failed', 'http_422'], requestShape: ['provider' => 'string', 'providerUserId' => 'string', 'nickname' => '?string', 'avatarUrl' => '?string', 'linkedAt' => '?datetime'], query: ['source' => 'string!'])]
    #[Returns(shape: ['reference' => 'string', 'userId' => 'string', 'provider' => 'string', 'providerUserId' => 'string', 'linkedAt' => 'datetime'])]
    public function socialIdentity(Request $request, string $reference, ActionDispatcher $dispatcher): JsonResponse
    {
        $link = $dispatcher->dispatch(
            LinkImportedSocialIdentity::class, $request->attributes->get('brand'), $this->source($request), $reference, $request->json()->all(),
        );

        return response()->json(['data' => [
            'reference' => $reference,
            'userId' => $link->user_id,
            'provider' => $link->provider,
            'providerUserId' => $link->provider_user_id,
            'linkedAt' => $link->linked_at->toIso8601ZuluString(),
        ]]);
    }

    #[Endpoint(summary: 'Grant roles to an imported account (additive)', errors: ['validation_failed', 'http_422'], requestShape: ['roles' => 'string[]'], query: ['source' => 'string!'])]
    #[Returns(shape: ['reference' => 'string', 'roles' => 'string[]'])]
    public function roles(Request $request, string $reference, ActionDispatcher $dispatcher): JsonResponse
    {
        $roles = $request->validate(['roles' => ['required', 'array'], 'roles.*' => ['string', 'max:191']])['roles'];

        return response()->json(['data' => [
            'reference' => $reference,
            'roles' => $dispatcher->dispatch(AssignImportedAccountRoles::class, $request->attributes->get('brand'), $this->source($request), $reference, $roles),
        ]]);
    }

    #[Endpoint(summary: 'List the accounts imported from a source', errors: ['http_422'], query: ['source' => 'string!'])]
    #[Returns(list: true, shape: ['reference' => '?string', 'id' => 'string', 'username' => 'string', 'name' => 'string', 'email' => '?string', 'hasPassword' => 'bool', 'steamId' => '?string', 'verified' => 'bool', 'member' => 'bool', 'roles' => 'string[]'])]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $page = $dispatcher->query(ImportedAccountsQuery::class, $this->source($request), (string) $brand->getKey())
            ->cursorPaginate(max(1, min((int) $request->query('limit', 200), 200)));

        return ListEnvelope::from($page, fn (User $user): array => [
            'reference' => $user->getAttribute('reference'),
            'id' => $user->id,
            'username' => $user->username,
            'name' => $user->name,
            'email' => $user->email,
            'hasPassword' => $user->getRawOriginal('password') !== null,
            'steamId' => $user->socialIdentities->firstWhere('provider', 'steam')?->provider_user_id,
            'verified' => $user->email_verified_at !== null,
            'member' => (bool) $user->getAttribute('is_member'),
            'roles' => json_decode((string) $user->getAttribute('role_keys'), true, 512, JSON_THROW_ON_ERROR),
        ]);
    }

    private function source(Request $request): string
    {
        $source = (string) $request->query('source', '');
        abort_if($source === '', 422, 'source is required');

        return $source;
    }
}
