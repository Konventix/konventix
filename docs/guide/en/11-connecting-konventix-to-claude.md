# Connecting Konventix to Claude

Konventix's MCP server lets AI applications such as Claude (Claude Desktop, Claude Code, the connectors on claude.ai) work with your instance's data: read and change events, registration types, quotas, coupons, seating plans, legal texts and more. The application acts **with your rights**, not with its own. Why it is built this way: [ADR-0096](../../decisions/0096-mcp-server-on-its-own-host-with-oauth-2-1.md).

**Nothing works until the operator has prepared it.** The MCP server is **off** on every instance until two things have happened:

1. Whoever runs the instance has given it its own **MCP host** (for example `mcp.your-instance.example`). The host is set at install (`konventix:install --mcp-host`, a value in the Helm chart), not in the console. With no host there is no MCP server.
2. An operator admin has switched **MCP server enabled** on under **Operator settings**. Switched off, the host answers every request with an error, and grants already made rest until the switch is back on.

- [For everyone who connects](#for-everyone-who-connects): connect, approve, disconnect
- [What the application may do](#what-the-application-may-do)
- [For operators](#for-operators): switching on, blocking clients

## For everyone who connects

You need an account on the instance with at least one role. Without a role the approval page turns you down: there would be nothing the application could act with.

### Connect

The server's address is `https://<MCP host>/mcp`. You enter it once; everything else (registration, sign-in, approval) happens automatically.

- **Claude Desktop and claude.ai:** open the connector settings, choose **Add custom connector** and enter the address. Claude then opens a browser window for your approval.
- **Claude Code:** `claude mcp add --transport http konventix https://<MCP host>/mcp`, then `/mcp` in Claude Code and choose **Konventix** to sign in.

### Approve

In the browser you sign in as usual, on your instance's console address, with everything that works there otherwise (password, passkey, single sign-on). Then you see the **Connect an application** page:

- the application's **name**. The application chose it itself; do not rely on it alone, and look at
- **You will be sent back to**: the address your browser goes to after you approve. For Claude on your own computer it reads `127.0.0.1` or `localhost` with "an application on this computer", for claude.ai it reads `claude.ai`;
- who you are signed in as, and the note that the application acts **with your rights**: it can read and change everything you can, in every brand where you hold a role, until you disconnect it.

Only approve applications you have just started yourself. **Approve** completes the connection, **Cancel** refuses it. The page appears for every new connection, even for an application you connected before.

### Disconnect

Under **Extensibility › Connected applications** you see every application you approved, with when it was connected and last used. **Disconnect** ends the grant at once: the application's next call fails. To use it again you connect and approve again.

A grant also ends on its own when you do not use the application for two weeks (refresh token) or 90 days after you approved it, however often it was used; and immediately when your account is locked, deleted or merged into another, or when you change or reset your password or log out your other sessions.

## What the application may do

- **Exactly your rights, checked again on every call.** If someone takes a role from you, it takes effect on the next call. Whatever you may not do fails with an error and nothing is written.
- **Brands:** most tools take the brand as an argument. Claude first asks `list_brands` which ones you may see. A brand where you hold no role does not exist for the application.
- **Only the tools you may use are listed.** Claude is shown the tools your roles allow, so a person with a narrow role sees a short list. The list is read again each time Claude asks for it, so a removed role is gone from the next list. A tool of a module that is switched off for every brand you can work in is not listed either. The list is a convenience: every call is still checked, and a tool that is not listed still refuses you if it is called.
- **Everything the token API (`/v1`) can do,** reading and writing, with the same checks: events, venues, registration types, quotas, coupons, legal texts, FAQ, seating plans, imports, a brand's page settings, an event's programme (tracks, places, competition selection, items), sponsors with their event and competition selections (logos are picked from the brand's media list; Claude cannot upload a file, the token API can) and the crew planning of Staffing (teams, shifts, who is on which shift, assigning, confirming, declining and releasing; not taking or giving back a shift, which are the helper's own), and the planning of Competition (disciplines, competitions, publishing, cancelling, prizes, stages and their plans, board pauses, closing and reopening signup, starting; not the tournament desk), the entries of News and announcements (publishing sends no mail unless the call says `notify: true`) and, read only, Messaging (the delivery log without mail text, the Sperrliste, template keys and the mail budget). What `/v1` cannot do, Claude cannot do either.
- **Dry run:** where the API offers it, the tool takes `dryRun: true`. It then shows what would happen and saves nothing. Writing tools also take an `idempotencyKey`, so a repeated call does not act twice.
- **Record:** every writing call is in the audit log, with you as the person and the application beside you. Reads are not recorded, except those that return people (the imported lists, the Staffing roster and the member search, the delivery log and the Sperrliste): for those the call is recorded with you and the application, not with the data. No access key and no content is ever logged there.
- **Limits:** 120 calls per minute per person and application. Access keys (access tokens) live 30 minutes and are renewed automatically.

Whether Claude asks you before a write is Claude's decision per tool, based on the hints Konventix sends (read only, changes existing data, safe to repeat). Do not rely on it: only give applications rights you would trust them with without asking. If you want less risk, connect with an account that has only the roles needed.

## For operators

### Switching on

1. Have whoever runs the instance set the MCP host (see above) and provide the keys for the access keys.
2. **Operator settings**, switch **MCP server enabled**. The note beneath it names the host, or says none is configured.
3. Switching on and off is in the audit log. Switching off does **not** end any connection; to end all of them now, use **Revoke all MCP connections** beside the switch (also in the audit log). Everyone then approves again.

### Seeing and blocking clients

Under **Extensibility › MCP clients** (permission `extensibility.manage-mcp-clients`, operator admins only) you see every application anyone approved, with the number of people and the last use. **Block** ends every grant to that client at once, for everybody; the next call fails. A blocked client can no longer sign in. An application can register again, and every person then approves again.

If you do not recognise an application, block it: blocking costs nothing except that people who used it connect again.

### Privacy

Connected applications, approvals and times are in the person's data export. When their account is deleted, their grants and tokens are deleted.
