<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Carbon;
use Laravel\Passport\Client;

/**
 * An OAuth client of the MCP host (Passport's client model, ADR-0096): a
 * public client — no secret — registered by an AI application through
 * dynamic registration (RFC 7591) for exactly one operator. It has no
 * privileges of its own: it can only ever act with the rights of a person
 * who consented to it, and only on its operator's MCP host.
 *
 * @property string $id
 * @property string $operator_id
 * @property string $name
 * @property list<string> $redirect_uris
 * @property list<string> $grant_types
 * @property bool $revoked
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property string|null $revoked_by_user_id
 */
class McpClient extends Client
{
    /**
     * The id is a UUID (Passport's convention); the other columns are written by
     * the registrar with `forceFill`, never from request input.
     *
     * @var array<string>|bool
     */
    protected $guarded = ['id'];

    /**
     * Never confidential here: a secret on a client the user cannot keep
     * secret (a desktop app, a connector) would be theatre, and PKCE is
     * mandatory for public clients.
     */
    public function confidential(): bool
    {
        return false;
    }

    /**
     * A client never skips the consent screen (D-MCP-02: no privileges until
     * a person consents, every time a grant is made).
     */
    public function skipsAuthorization(Authenticatable $user, array $scopes): bool
    {
        return false;
    }

    /**
     * @return Attribute<string, never>
     */
    protected function host(): Attribute
    {
        return Attribute::get(fn (): string => (string) (parse_url($this->redirect_uris[0] ?? '', PHP_URL_HOST) ?? ''));
    }
}
