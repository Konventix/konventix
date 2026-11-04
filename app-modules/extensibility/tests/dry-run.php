<?php

declare(strict_types=1);

/*
| What tests/Feature/DryRunTest.php needs to know about this module's routes.
| The MCP host's routes (ADR-0096) answer on the operator's MCP host only and
| are JSON for machines, not screens.
*/
return [
    'skipped' => [
        'mcp.discovery.resource' => 'OAuth discovery document on the MCP host only (RFC 9728)',
        'mcp.discovery.server' => 'OAuth discovery document on the MCP host only (RFC 8414)',
        'mcp.oauth.authorize' => 'OAuth authorization endpoint on the MCP host only; hands over to the console host',
        'mcp.endpoint.not-allowed' => 'MCP endpoint on the MCP host only (answers 405 to GET anyway)',
        'mcp.consent.show' => 'OAuth consent screen: needs a signed authorization request (client, PKCE) in the query; its own tests cover it',
    ],
];
