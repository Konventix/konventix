<?php

declare(strict_types=1);

namespace Konventix\Platform\Mcp;

use InvalidArgumentException;

/**
 * One tool a module offers to the MCP server (D-MCP-05): a name, and the
 * `/v1` endpoint it stands for. Nothing is exposed that a module did not
 * list here.
 *
 * A tool is *bound to its endpoint by route name* and runs that endpoint's
 * controller — the same validation, Data classes, Actions and capability
 * checks as the token API (D-MCP-01, ADR-0015) — as the person who approved
 * the client. The tool therefore has no authorization of its own to get
 * wrong: it cannot do what the endpoint's Action would refuse the person.
 *
 * The annotations are decided here, not guessed from the HTTP method alone,
 * because an honest `destructiveHint` is a judgement about the Action
 * (`DELETE` always destroys; a `POST .../disable` or `...:publish` changes
 * state that cannot simply be set back):
 *
 * - `readOnly`  — true for a GET, never for anything else;
 * - `destructive` — the call deletes or irreversibly changes existing data;
 * - `idempotent` — repeating the call with the same arguments has no further effect;
 * - `personalData` — a read that returns people's personal data (the
 *   `list_imported_*` tools): the call is recorded in the audit trail with the
 *   person, the client and the tool, though reads are not otherwise.
 *
 * - `capabilities` — which permissions make the tool worth *listing* for a
 *   person (ADR-0096 amendment, #667). Leave it `null` (the default): the
 *   Extensibility module reads them off the endpoint's own controller — the
 *   `AuthorizingAction`s and `Query`s it dispatches — so there is no second
 *   list to keep in step. Pass a list of permission names only to override
 *   that, or `[]` for a tool every person with a role may see (`whoami`,
 *   `list_brands`). Listing is a courtesy that spares an AI client context; it
 *   never replaces the endpoint's own check, which still runs on every call.
 *
 * `destructive` also covers an upsert or an import that may overwrite what is
 * already stored: an MCP client may skip its confirmation prompt for a
 * non-destructive tool, and "create or update by reference" is not that.
 */
final readonly class McpToolSpec
{
    public function __construct(
        public string $name,
        public string $module,
        public string $route,
        public string $title,
        public ?string $description = null,
        public bool $destructive = false,
        public ?bool $idempotent = null,
        public bool $personalData = false,
        /** @var list<string>|null null: derived from the endpoint; []: needs none */
        public ?array $capabilities = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{2,63}$/', $name) !== 1) {
            throw new InvalidArgumentException("MCP tool name [{$name}] must be snake_case, 3-64 characters.");
        }
    }
}
