# Connecting an MCP client to OrangeHRM

Prototype status, 2026-09-14. Ships read-only: 70 read tools switched on, every
other endpoint available but switched off. See [`../README.md`](../README.md) for
what is and is not implemented.

## Before you enable this

Connecting an AI assistant gives it **the full API authority of whoever logs in**.
There are no granular OAuth scopes in OrangeHRM Starter today, so a connected
assistant can read anything that user can read through the web UI or REST API.

What limits exposure:

- Every tool call runs as the authenticated user and passes the same
  `ohrm_api_permission` check the REST API enforces. An ESS user sees ESS data.
- Reads, creates, updates and deletes are four separate switches, and only Read
  ships on. A write tool is refused unless an administrator turns on both the verb
  and the API it belongs to.
- Sign-in for an assistant is refused while MCP is switched off, and for a person
  whose user role is not allowed on this screen: no consent page and no token.
  The same check runs when a token is refreshed, so switching MCP off or removing
  a role also stops existing connections from renewing. They have to be
  authorised again afterwards.
- An MCP token works on the MCP endpoint only. The REST API refuses it with
  `403 insufficient_scope`, reads included, so the token cannot step around the
  settings on this screen. Turning MCP off therefore stops the assistant, though
  its tokens stay valid until they expire. Tokens cannot be revoked one at a time.
  To cut one off, disable its OAuth client or its user; this takes effect on the
  next call (see "Cutting off an assistant").
- Credentials, authentication configuration, purge and password endpoints are
  excluded in code and cannot be enabled by anyone. Endpoints that exist only to
  serve the web UI -- validation checks, menus, themes -- ship without a row and
  so are unavailable, though they are not blocked: a row added to
  `ohrm_mcp_api_permission` brings one back if you need it.
- Every call writes a row to `ohrm_mcp_audit_log` with user, session, tool,
  endpoint, status, latency and a SHA-256 digest of the arguments. Raw argument
  values are not stored, but the digest is not anonymity: a low-entropy argument
  such as an employee number can be matched by hashing candidate values, so
  anyone who can read the audit table can tell which calls concerned the same
  record.
- Purging an employee removes their user account, but the audit log keeps the
  user ID on each of their past calls. This is deliberate: the log has no foreign
  key to the user, so that a purge cannot erase the record of what was done.
  Plan retention with that in mind.
- Admin, then Configuration, then MCP Configuration is where all of this is set. It
  flags which APIs hold personal data (`Personal`) or compensation, immigration,
  evaluation and attachment data (`Highly sensitive`); none of the highly
  sensitive ones ships enabled.

What does not limit it:

- No per-tool consent, and no way to grant an assistant less authority than the
  user has.
- **Any registered OAuth client can connect.** A token issued to an application
  you registered for something else -- a payroll sync, a reporting tool -- is
  accepted here too. The token carries only its own user's authority, so this is
  not privilege escalation, but it does mean the AI surface is open to every
  application on the instance rather than the one you had in mind. If that
  matters, register a client for the assistant and no others, or disable the
  ones that should not reach it.

  The one exception is the OrangeHRM mobile app, whose tokens are always
  refused: its registration cannot be edited, so its redirect URI can never be
  pointed at an assistant.

## Cutting off an assistant

In order of bluntness.

- **Disable the OAuth client** (Admin, then Configuration, then the OAuth screen).
  Takes effect on the next request: it can no longer obtain or refresh a token,
  and the tokens it already holds stop working immediately. Reversible -- enable
  it again and existing tokens resume, because nothing was destroyed.
- **Disable the user, or terminate their employee record.** Also takes effect on
  the next request, and covers every application that user has authorised, not
  just the assistant. The user's tokens are revoked, refresh tokens included, so
  enabling the account again does not bring the connection back: each application
  has to be authorised again. Deleting the user does the same.
- **Delete the OAuth client.** Destroys its tokens outright, through a cascade on
  `ohrm_oauth2_access_token`. Not reversible: every user has to authorise again
  from scratch once you re-register it.
- **Turn MCP off entirely** with the switch on the MCP Configuration screen. The
  AI surface closes, and an assistant's token has nowhere else to go: the REST API
  refuses it. A token issued to an ordinary client, with no `mcp:read` scope, is
  not affected and keeps its REST access.

Three things end tokens without an administrator:

- **A password change revokes all of that user's tokens**, whoever makes the
  change: the user, an administrator or a password reset.
- **An application can hand its own token back** at `/oauth2/revoke` (RFC 7009),
  which is what an assistant does when a person disconnects it.
- **A code or a refresh token presented twice ends the grant.** Each is used
  once, so a second use means a copy exists; every token that application holds
  for that person is revoked and they have to authorise it again.

What is still missing is a screen: there is no list of the applications a person
has connected, and no button to revoke one token. Signing out of the web UI does
not touch tokens. If you believe one token specifically has leaked, disable or
delete its client, or change the user's password.

## 1. Requirements

- OrangeHRM 5.10 (this branch). Confirm with `php bin/console mcp:doctor`.
- The `mcp` module enabled. It ships enabled.
- **TLS.** The server refuses MCP requests over plain HTTP unless the host is
  localhost. Behind a reverse proxy, forward `X-Forwarded-Proto`. The check
  honours that header from any caller, so it is a deployment guard, not a
  control: it does not stop a client that sets the header itself.

## 2. Register an OAuth client

Claude needs none: a fresh 5.10 install ships `Orange MCP` for claude.ai and
`orangehrm_claude_code` for Claude Code (redirect `http://localhost:38080/callback`).
See [`HOSTED-SETUP.md`](HOSTED-SETUP.md), section 3. The rest of this section is for
other products.

One client per AI product. Admin, then Configuration, then Register OAuth Client:

| Field | Value |
|---|---|
| Name | the product, e.g. `Claude Code` |
| Redirect URI | the product's callback (see below) |
| Confidential | **off** |

Leaving Confidential off makes it a public client, which forces PKCE and issues
no secret. Save, then copy the generated `client_id`.

### Which redirect URI

This is the part that is not yet settled. Vendors do not publish these as setup
constants because the MCP ecosystem assumes dynamic client registration, which
OrangeHRM does not implement. Capture the real value instead:

1. Register a throwaway client with any placeholder redirect URI.
2. Start the connection from the AI product.
3. When the browser lands on the OrangeHRM authorize or error page, read
   `redirect_uri` out of the address bar.
4. Put that exact value in the real client.

Matching rules, verified in league/oauth2-server 8.4.2:

| URI shape | Matching |
|---|---|
| `http://127.0.0.1:PORT/path`, `http://[::1]:PORT/path` | port ignored, **everything else exact** |
| anything else, **including `http://localhost:PORT/path`** | exact string match |

Only the numeric loopback hosts are treated as loopback. A client using the
literal spelling `localhost` with a rotating port cannot be registered by hand.

## 3. Connect

```bash
claude mcp add --transport http orangehrm \
  https://<your-host>/<subpath>/web/index.php/api/mcp
```

On this dev box the URL is:

```
https://php74/orangehrm_57/web/index.php/api/mcp
```

The client fetches the discovery documents, opens a browser at the OrangeHRM
login, you sign in **as yourself**, approve the consent screen, and the client
stores the token. Access tokens last 30 minutes and refresh automatically;
refresh tokens last a month.

Claude's web connectors cannot reach a local host. They run on Anthropic's
servers and need a publicly resolvable HTTPS URL with a real certificate.

## 4. Verify

```
Ask the assistant: "who am I in OrangeHRM?"
```

It should call `rest_get_pim_myself` and answer with your own employee
record. Then confirm the audit trail:

```sql
SELECT tool_name, response_status, latency_ms, created_at
FROM ohrm_mcp_audit_log ORDER BY id DESC LIMIT 5;
```

## Available tools

Every tool is derived from the REST API, one per operation, named after the
method and path — `GET /api/v2/pim/employees/{empNumber}` becomes
`rest_get_pim_employees_by_empNumber`. 430 are in the shipped catalog and 65 of
them ship enabled. Use `mcp_discover_tools` with a phrase like "leave balance"
to find one rather than paging the whole catalog.

A few useful starting points:

| Tool | Returns |
|---|---|
| `rest_get_pim_myself` | the authenticated user's employee record |
| `rest_get_pim_employees` | employees visible to you |
| `rest_get_admin_job_titles` | job titles with ids |
| `rest_get_leave_leave_types` | leave types with ids |

`tools/list` shows only tools that pass all four gates: the endpoint is not
excluded in code, the verb is switched on, the API is enabled on the MCP Configuration
screen, and your own role permits it. So an ESS user sees fewer than an admin,
and an admin sees fewer than the catalog holds.

## Renaming an API

The names on the MCP Configuration screen live in `ohrm_mcp_api_permission.label`,
seeded from the shipped wording and editable afterwards.

```sql
-- call it whatever your organisation calls it
UPDATE ohrm_mcp_api_permission
   SET label = 'Compensation Record'
 WHERE api_name = 'OrangeHRM\\Pim\\Api\\EmployeeSalaryComponentAPI';

-- back to the shipped wording
UPDATE ohrm_mcp_api_permission SET label = NULL WHERE api_name = '...';
```

A NULL label falls back to a name derived from the API class, which is close to
the shipped wording but not always identical -- the shipped list lives in
`installer/Migration/V5_10_0/api-catalog.yaml`. Upgrades only fill labels that
are still NULL, so an edit survives, at the cost of not receiving later
rewording from us.

The same row carries `sensitivity`, a level rather than a name: `0` ordinary,
`10` sensitive. The numbers are spaced so a tier can be added between them
later without renumbering. Unlike the label, an upgrade rewrites this one.

## Prompts

Prompts are stored in `ohrm_mcp_prompt`, not in code, so they can be changed on
a running instance without a release. Four ship enabled.

```sql
-- what a client is being offered
SELECT name, title, is_enabled FROM ohrm_mcp_prompt;

-- reword one
UPDATE ohrm_mcp_prompt
   SET template = 'Show my leave balance and flag anything expiring this period.'
 WHERE name = 'my_leave_balance';

-- stop offering one, without losing it
UPDATE ohrm_mcp_prompt SET is_enabled = 0 WHERE name = 'attendance_this_week';

-- add your own
INSERT INTO ohrm_mcp_prompt (name, title, description, arguments, template, is_enabled)
VALUES (
  'probation_due',
  'Probation reviews due',
  'List employees whose probation ends in the next month.',
  '[{"name":"month","description":"Month to check, e.g. 2026-10.","required":false}]',
  'List employees whose probation period ends in {{month}}, with their supervisor and job title.',
  1
);
```

`template` is plain text. `{{name}}` placeholders are replaced with the
arguments the client supplies; one with no matching argument is left visible in
the text, so a typo shows up rather than silently changing the request.
`arguments` is a JSON array of `{name, description, required}` — if it is
malformed the prompt still lists, just without arguments.

Clients cache the list, so reconnect after editing.

## Troubleshooting

**401 on every call.** Expected before authorizing. Confirm the pointer is
present:

```bash
curl -sk -i -X POST https://<host>/<subpath>/web/index.php/api/mcp \
  -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"ping"}' \
  | grep -i www-authenticate
```

**Error -32099, insecure transport.** Not TLS and not localhost. Terminate TLS at
the proxy and forward `X-Forwarded-Proto: https`.

**The client authenticates against the wrong server, or the flow dies after the
consent screen.** Follow the three hops a client follows:

```bash
# 1. the pointer your server hands out
curl -sk -i -X POST https://<host>/<subpath>/web/index.php/api/mcp \
  -H 'Content-Type: application/json' -d '{}' | grep -i www-authenticate

# 2. that document names the authorization server: the app path, not the bare host
curl -sk https://<host>/<subpath>/web/index.php/.well-known/oauth-protected-resource

# 3. the client tries two host-root URLs first, then THIS, inside the application
curl -sk https://<host>/<subpath>/web/index.php/.well-known/openid-configuration
```

The two host-root URLs the client tries before step 3 are
`https://<host>/.well-known/oauth-authorization-server/<subpath>/web/index.php` and
`https://<host>/.well-known/openid-configuration/<subpath>/web/index.php`. A 404
from them is expected on a subpath install. If something else on the host answers
either with a document of its own, the client uses that one and is sent to the
wrong server: remove it, or give this instance its own hostname.

Since 2026-12-15 the issuer is the app path, so a subpath install needs no
host-root rewrite for a client that follows the MCP specification from 2025-06-18
onwards. An older client asks the host root for
`/.well-known/oauth-authorization-server` only; the rules for that case are in
[`WEB-SERVER-AND-CLIENT-SETUP.md`](WEB-SERVER-AND-CLIENT-SETUP.md).

**Discovery 404.** Both documents must resolve:

```bash
curl -sk https://<host>/<subpath>/web/index.php/.well-known/oauth-protected-resource
curl -sk https://<host>/<subpath>/web/index.php/.well-known/openid-configuration
```

A web-server 404 here (not OrangeHRM's) means a rule answered before PHP did,
usually one that blocks paths beginning with a dot.

**Error -32000, module disabled.** Enable `mcp` under Admin, Configuration,
Modules.

**invalid_request from the token endpoint, mentioning the code verifier.** PKCE
verifiers must be 43 to 128 characters from `[A-Za-z0-9-._~]`.

**Empty tool results.** Usually correct. A fresh install has no job titles or
leave types. Check with `SELECT COUNT(*) FROM ohrm_job_title;`.

**`DEPTH_ZERO_SELF_SIGNED_CERT`.** The client rejected your certificate. Use a
real one. For a development box only, either trust the specific certificate:

```bash
openssl s_client -connect <host>:443 -servername <host> </dev/null 2>/dev/null \
  | openssl x509 -outform PEM > /path/to/host.pem
NODE_EXTRA_CA_CERTS=/path/to/host.pem claude
```

**`ERR_TLS_CERT_ALTNAME_INVALID`.** The certificate is trusted but was issued for
a different name than the one you are calling. Either call the host by a name the
certificate covers, adding an nginx `server_name` for it, or use a certificate
matching the hostname you use. Trusting the certificate does not waive the
hostname check.

## Connecting Claude Code

Register a public OAuth client whose redirect URI is `http://localhost:8080/callback`,
then:

```bash
claude mcp add --transport http --scope user \
  --client-id <client_id> --callback-port 8080 \
  orangehrm https://<host>/<subpath>/web/index.php/api/mcp
```

`--callback-port` matters: without it Claude Code picks a random port, and since
the OAuth server matches the `localhost` spelling exactly including the port, a
random one can never be pre-registered.

Claude Code finds the authorization-server metadata by itself (see the three-hop
check above). If a client version does not, point it straight at the app-path
document by adding to the server's entry in `~/.claude.json`:

```json
"oauth": {
  "clientId": "<client_id>",
  "callbackPort": 8080,
  "authServerMetadataUrl":
    "https://<host>/<subpath>/web/index.php/.well-known/oauth-authorization-server"
}
```

Then start Claude Code and run `/mcp` to complete sign-in. A browser opens on the
OrangeHRM login; sign in as yourself and approve.
