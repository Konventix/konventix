<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Community\Actions\AcceptConnection;
use Konventix\Community\Actions\BlockConnection;
use Konventix\Community\Actions\DeclineConnection;
use Konventix\Community\Actions\RemoveConnection;
use Konventix\Community\Actions\RequestConnection;
use Konventix\Community\Actions\WithdrawConnection;
use Konventix\Community\Connections\ContactsPage;
use Konventix\Community\Exceptions\ConnectRefused;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Community\Queries\ConnectionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;

/**
 * Connect (#655, D-BDG-04/05): the request from a profile and the answers on
 * "My contacts". `auth` on every route; rows come from `ConnectionsQuery`, so
 * a connection that is not yours is a 404, never a 403 on a ULID.
 */
final class ConnectController
{
    /**
     * Where a signed-out viewer's "Connect" goes: the `auth` middleware sends
     * them to the login with this URL as the intended one, and after signing in
     * they land back on the profile (never a write on a GET).
     */
    public function start(string $username): RedirectResponse
    {
        return redirect()->route('community.profile.show', ['username' => $username]);
    }

    public function contacts(Request $request, ActionDispatcher $dispatcher, ContactsPage $page): Response
    {
        return Inertia::render('community/Contacts', $page->props($dispatcher, (string) $request->user()?->getAuthIdentifier(), $request->user()));
    }

    public function request(Request $request, string $username, ActionDispatcher $dispatcher): RedirectResponse
    {
        $viewer = $request->user();
        abort_if($viewer === null, 401);

        $resolved = app(ProfileAccess::class)->resolve($username, $viewer);
        abort_if($resolved === null, 404);

        try {
            $connection = $dispatcher->dispatch(RequestConnection::class, (string) $viewer->getAuthIdentifier(), (string) $resolved['profile']->getKey());
        } catch (AuthorizationDenied) {
            abort(403);
        } catch (ConnectRefused $refused) {
            return back()->withErrors(['connect' => $refused->participantMessage()]);
        }

        assert($connection instanceof ProfileConnection);
        Inertia::flash('toast', ['type' => 'success', 'message' => $connection->status->value === 'accepted' ? __('You are now connected.') : __('Request sent.')]);

        return back();
    }

    public function accept(Request $request, string $connection, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->answer($request, $connection, $dispatcher, AcceptConnection::class, __('You are now connected.'));
    }

    public function decline(Request $request, string $connection, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->answer($request, $connection, $dispatcher, DeclineConnection::class, __('Request declined.'));
    }

    public function withdraw(Request $request, string $connection, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->answer($request, $connection, $dispatcher, WithdrawConnection::class, __('Request withdrawn.'));
    }

    public function remove(Request $request, string $connection, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->answer($request, $connection, $dispatcher, RemoveConnection::class, __('Contact removed.'));
    }

    public function block(Request $request, string $connection, ActionDispatcher $dispatcher): RedirectResponse
    {
        $row = $this->own($dispatcher, $connection);
        $userId = (string) $request->user()?->getAuthIdentifier();

        try {
            $dispatcher->dispatch(BlockConnection::class, $userId, $row->otherUserId($userId), (string) app(BrandContext::class)->id());
        } catch (ConnectRefused $refused) {
            return back()->withErrors(['connect' => $refused->participantMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Person blocked.')]);

        return back();
    }

    /**
     * @param  class-string  $action
     */
    private function answer(Request $request, string $connection, ActionDispatcher $dispatcher, string $action, string $done): RedirectResponse
    {
        $row = $this->own($dispatcher, $connection);

        try {
            $dispatcher->dispatch($action, $row);
        } catch (AuthorizationDenied) {
            abort(404);
        } catch (ConnectRefused $refused) {
            return back()->withErrors(['connect' => $refused->participantMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }

    private function own(ActionDispatcher $dispatcher, string $id): ProfileConnection
    {
        $row = $dispatcher->query(ConnectionsQuery::class)->whereKey($id)->first();
        abort_unless($row instanceof ProfileConnection, 404);

        return $row;
    }
}
