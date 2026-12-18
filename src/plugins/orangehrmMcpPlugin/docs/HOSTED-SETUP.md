# Setting up the MCP server on a hosted OrangeHRM instance

_Covers the `mcp` branch as of 2026-12-15. For the developer's local setup, and for the
connection steps and the redirect-URI rules, see [`SETUP.md`](SETUP.md). For the web-server
rules, certificate, client registration and Claude Code connection step by step, see
[`WEB-SERVER-AND-CLIENT-SETUP.md`](WEB-SERVER-AND-CLIENT-SETUP.md). Where the documents
disagree, this document is current._

This guide is for an administrator who runs OrangeHRM on a server other people use,
and who wants an AI assistant to read HR data on behalf of those people.

## 1. What you are allowing

An assistant connected through this server acts **as the signed-in person**. It can
read whatever that person can read in the web UI and the REST API, and nothing more.
Three limits apply on top of that:

- **Read only.** This release serves read tools only. Create, update and delete are
  not built, so turning their switches on does nothing.
- **Module scope.** Only PIM, Leave, Attendance and Time are exposed. Other modules
  have no tools, whatever their permission rows say.
- **Token scope.** A token issued to an assistant carries `mcp:read`. Such a token
  is refused any write method on REST and on MCP.

Two things remain true that you should decide on before going live:

- A token issued without `mcp:read` gives the same access as the REST API. Mark every
  assistant client as an AI assistant (step 3) so that cannot happen.
- A person who signs in through OpenID can approve an assistant. How well your
  identity provider signs people in, and how its accounts map to OrangeHRM users,
  decides who the assistant acts as.

## 2. Requirements

- OrangeHRM 5.10 from this branch, with its migrations run. The 5.10 migration adds the
  scope column to access tokens and the assistant flag to OAuth clients. An install
  that predates them must run the migration; do not add the columns by hand.
- **HTTPS.** The server refuses MCP requests over plain HTTP. Localhost is the only
  exception, and it is for development.
- The `mcp` module enabled. It ships enabled.
- The release package, which contains `build/orangehrm-v2.json`. The tool descriptions
  are read from that file. Without it, tools work but have no descriptions, and
  `mcp:doctor` reports a failure (step 6).

### The reverse proxy

Most hosted installs sit behind a proxy. Three things must be true:

1. **Forward the protocol.** The proxy must send `X-Forwarded-Proto: https` and the
   public `Host`. The discovery documents are built from these headers.
2. **Pass the discovery paths through to OrangeHRM.** An MCP client reads
   `/.well-known/oauth-protected-resource` and `/.well-known/openid-configuration` under
   the install path (for example `/hr/web/index.php/.well-known/…`). The proxy must not
   block paths that begin with a dot. Nothing is needed on the host root, even on a
   subpath install, for a client that follows the current MCP specification;
   [`WEB-SERVER-AND-CLIENT-SETUP.md`](WEB-SERVER-AND-CLIENT-SETUP.md) explains why, and
   has host-root rules for older clients. `mcp:doctor` checks this with its discovery test.
3. **Limit request rates.** The application has no rate limit of its own. Set one at the
   proxy for the MCP path, for example 60 requests per minute per client address, and
   tune it to your usage.

The TLS check trusts `X-Forwarded-Proto` from any caller, so it guards against
accidental plain HTTP but does not stop a client that sets the header itself. Keep the
proxy in front of the application, not beside it.

## 3. Register an OAuth client for each assistant

**Claude needs no registration.** A fresh 5.10 install ships with two clients, both
flagged as AI assistants:

| Product | Client ID | Redirect URI |
|---|---|---|
| claude.ai, Claude Desktop and Cowork | `Orange MCP` | `https://claude.ai/api/mcp/auth_callback` |
| Claude Code, through the OrangeHRM plugin | `orangehrm_claude_code` | `http://localhost:38080/callback` |

They are ordinary clients: disable one to stop that product, and edit the redirect URI
if the vendor changes its callback. Do not change the Claude Code client's ID or port,
because the plugin has both built in. An instance that ran the 5.10 migration before
2026-12-18 does not have these rows; register them by hand with exactly these values.

For any other product, register one client per product. Go to
**Admin, then Configuration, then Register OAuth Client**.

| Field | Value |
|---|---|
| Name | the product, for example `Claude Code` |
| Redirect URI | the product's callback. See the rules in [`SETUP.md`](SETUP.md#which-redirect-uri). |
| Confidential | **off** (a public client, which uses PKCE and has no secret) |
| AI assistant | **on** |

### Redirect URIs by product

Enter the value for the product in the **Redirect URI** field. Only Claude's value is
published by its vendor. The others are either server-specific or not confirmed, so check
them before you register a client. Checked 2026-12-15.

| Product | Redirect URI | Status | Source |
|---|---|---|---|
| claude.ai and Claude Desktop (a connector added in Claude's settings) | `https://claude.ai/api/mcp/auth_callback` | Published by Anthropic. Not yet measured against this server. | [Anthropic connector docs](https://www.claude.com/docs/connectors/building/authentication) |
| Claude Code (`claude mcp add`) | `http://localhost:<port>/callback`, with a port you choose and pass as `--callback-port <port>` | Measured with Claude Code 2.1.347 on 2026-12-15. It does **not** use the claude.ai value: with that registered, sign-in fails with `invalid_client`. | This project's test |
| ChatGPT, if your server advertises issuer identification (`authorization_response_iss_parameter_supported: true`) | `https://chatgpt.com/connector_platform_oauth_redirect` | Published by OpenAI | [OpenAI auth docs](https://developers.openai.com/plugins/build/auth) |
| ChatGPT, otherwise | `https://chatgpt.com/connector/oauth/{callback_id}`, where the callback ID is shown on the app's management page | Published by OpenAI | [OpenAI auth docs](https://developers.openai.com/plugins/build/auth) |
| Gemini CLI | Not confirmed. A third-party package copy suggests `http://localhost:7777/oauth/callback`, which is not verified. Check the Gemini CLI documentation before registering a value. | Not confirmed | [third-party docs copy](https://cdn.jsdelivr.net/npm/@office-ai/aioncli-core@0.30.6/dist/docs/tools/mcp-server.md) |
| Grok (Grok Bot) | Not confirmed. A user on the Cursor forum reports `https://www.cursor.com/agents/mcp/oauth/callback`. | Unofficial | [Cursor forum thread](https://forum.cursor.com/t/grok-bot-custom-mcp-oauth-fails-before-sign-in-redirect-uri-not-allowed/171877) |

Register the exact value. OrangeHRM matches HTTPS redirect URIs character for character,
and `http://localhost:<port>/callback` too, including the port. A client holds one
redirect URI, so claude.ai and Claude Code each need their own client.
For ChatGPT's per-connector URI, create the app first, then copy its callback ID.

Turning on **AI assistant** is the important switch. The client's consent then refuses
to issue a token unless the assistant asks for `mcp:read`, so the assistant never gets a
token with full REST access. The consent screen shows the refusal as `invalid_scope`.

Register only the assistants you use. A client you do not need is a route you do not
need.

Only enabled clients with this flag can use the assistant surface. A client without it
cannot ask for `mcp:read` at all: the consent screen refuses the request as
`invalid_scope`, and no code or token is issued. If you turn the flag off later, the
client's read-only tokens stop at their next refresh.

The mobile app's client cannot be used with this server, whatever you do: its tokens are
always refused here.

## 4. Turn MCP on and set its limits

Go to **Admin, then Configuration, then MCP Configuration**.

1. **Master switch.** Off until you have finished this section.
2. **Verb switches.** Only **Read** is offered. Leave it on.
3. **Allowed roles.** The roles whose members may connect an assistant. Start with the
   smallest set that needs it. A person outside the allowed roles is refused, even if
   they approve.
4. **Per-tool grid.** The tools for the four modules in scope, grouped by module. The
   counter at the top shows how many tools are enabled. Turn off any tool you do not
   want an assistant to use. Sensitive APIs are flagged `Personal` or `Highly sensitive`
   on this screen.
5. **Health checks.** The same five checks as `mcp:doctor`. While a check fails, the
   screen shows a blocked status. It does not stop you turning the master switch on, so
   fix every failure before you switch MCP on.

Every save that changes something is recorded in `ohrm_mcp_config_change_log` with the
actor, the settings that changed, and each tool's before and after state. The same
change is written to the application log at warning level.

## 5. Connect an assistant

The MCP endpoint is `https://your-host/<subpath>/web/index.php/api/mcp`, with the
subpath empty if OrangeHRM is at the root. Examples:

| OrangeHRM is at | MCP endpoint |
|---|---|
| `https://hr.example.com/` | `https://hr.example.com/web/index.php/api/mcp` |
| `https://hr.example.com/hr/` | `https://hr.example.com/hr/web/index.php/api/mcp` |
| `https://orangeos.orangehrmdev.com:8453/orangeos/` (local test instance) | `https://orangeos.orangehrmdev.com:8453/orangeos/web/index.php/api/mcp` |

Use the value from your own address bar, up to and including `/index.php`, then add
`/api/mcp`.

### Connect from claude.ai (web)

1. **Check the instance first.** `mcp:doctor` must pass, and the server must be reachable
   on the public internet. claude.ai connects from Anthropic's servers, so an instance
   that only an internal network can reach cannot be connected this way.
2. **Open the connector settings.**
   - Individual plans (Pro, Max, Free): go to **Customize, then Connectors**.
   - Team and Enterprise: an Owner adds the connector under **Organization settings, then
     Connectors**. Members then connect with their own accounts. Members who are not
     Owners cannot add a custom connector.
3. **Add a custom connector.** Click **Add custom connector**. Enter the name `OrangeHRM`
   and the endpoint URL exactly as above.
4. **Leave authentication on OAuth.** Do not add a header or an API key. Give the client
   ID `Orange MCP`, the client that ships for claude.ai (section 3).
5. **Wait for detection.** If claude.ai reads the discovery documents, the connector is
   marked **Detected**. If it is not, see the troubleshooting list below.
6. **Connect.** Click **Connect**, sign in to OrangeHRM as yourself, and approve the
   consent screen. The connector then shows as connected.

You cannot change the authentication settings of a connector after you add it. To change
them, remove the connector and add it again.

**Troubleshooting**

- **Not detected:** the discovery documents do not answer. Run `mcp:doctor` with the MCP
  server URL and fix the discovery check (section 2).
- **The consent screen says `access_denied`:** MCP is switched off, or the person's
  user role is not allowed under MCP Configuration (section 4).
- **The consent screen says `invalid_scope`:** the flag and the scope do not match.
  Either the client is flagged as an AI assistant and the assistant did not ask for
  `mcp:read`, or the assistant asked for `mcp:read` and the client is not flagged (turn
  on **AI assistant** for it, section 3). The first case has not been tested end to end,
  so confirm with Anthropic that claude.ai requests `mcp:read` before you rely on it.
  Until then, the connection may fail here.
- **Redirect mismatch:** the OAuth client's redirect URI must be exactly
  `https://claude.ai/api/mcp/auth_callback`.
- **Cannot add a connector:** on Team and Enterprise plans, only an Owner can add it.

### Connect from Claude Code

With the OrangeHRM plugin, the person installs it, enters the MCP endpoint when asked,
then runs `/mcp` and signs in. The plugin carries the shipped client ID and port, so
there is nothing else to enter. Port 38080 must be free on their machine.

Without the plugin, add the server by hand. With the shipped client that is
`--client-id orangehrm_claude_code --callback-port 38080`:

```bash
claude mcp add --transport http --client-id <client_id> --callback-port <port> \
  orangehrm https://your-host/<subpath>/web/index.php/api/mcp
```

The client ID is the one shown for the registered OAuth client, and the port is the one
in its redirect URI (`http://localhost:<port>/callback`). Without `--client-id`, Claude
Code tries to register itself, which this server does not offer, and the connection
fails. Without `--callback-port` it picks a random port that cannot match.

The client opens a browser at the OrangeHRM sign-in. The person signs in as themselves,
then sees the consent screen. The screen lists what the assistant asks for. Approving
it issues a token that works on the MCP endpoint only: the REST API refuses it.

The consent screen was written before scopes existed, so its wording is generic. Its
behaviour is correct: an assistant client that does not ask for `mcp:read` is refused
before the person can approve it.

Access tokens last 30 minutes. The client refreshes them without a new approval, and a
refreshed token keeps `mcp:read`.

## 6. Check the instance

From the server, run:

```bash
php bin/console mcp:doctor --host https://your-host/<subpath>/web/index.php/api/mcp
```

It prints five checks:

| Check | Passes when |
|---|---|
| MCP enabled | the module is on and the master switch is on |
| Assistant client registered | at least one enabled client flagged as an AI assistant exists |
| Assistants can find this server | from the MCP server URL, the protected-resource document answers and the sign-in details answer at one of the places an assistant looks |
| Secure connection | the host is HTTPS, or localhost |
| Tool descriptions available | `build/orangehrm-v2.json` exists and describes operations |

Any failure exits non-zero. Fix it before connecting an assistant. The same checks
appear on the MCP Configuration screen.

If the module row is switched off in the database, no screen can turn it back on. The
repair is `UPDATE ohrm_module SET status = 1 WHERE name = 'mcp';`, run by whoever
maintains the database.

## 7. Test with a limited user

Before you rely on the setup, sign in as an employee with the Employee (ESS) role,
connect an assistant, and ask it for data that person should not see, such as another
employee's leave. The answer must match what the web UI shows that person. This is the
main test that the permissions hold in practice.

Then ask it to create something, such as a leave request. The write must be refused:
the assistant cannot create data. Its token is also refused on the REST API directly,
for reads as well as writes.

## 8. Monitor

Two tables record what happened:

- `ohrm_mcp_audit_log`: one row for every tool call, including refused ones, with the
  user, the tool, the status and a SHA-256 digest of the arguments. The digest does
  not reveal the arguments, but a low-entropy argument such as an employee number can
  be matched by hashing candidate values, so limit who can read this table.
- `ohrm_mcp_config_change_log`: one row for every save that changes the MCP settings.

Example query for the last 20 calls:

```sql
SELECT created_at, user_id, tool_name, response_status
FROM ohrm_mcp_audit_log ORDER BY id DESC LIMIT 20;
```

There is no screen for either table yet, and nothing deletes old rows. Set a retention
period yourself and review the tables on a schedule.

Failures inside the server are logged under a correlation ID, which the assistant shows
to the person. Ask for that ID and search the application log for it. Messages are
redacted for tokens, long opaque strings and email addresses.

## 9. Cut off an assistant

In order of bluntness:

- **Turn MCP off** on the MCP Configuration screen. The assistant surface closes. Tokens
  still work on the REST API.
- **Disable the OAuth client.** Its tokens stop working on the next request, and it can
  no longer refresh. Enabling it again restores them.
- **Disable the user.** Their tokens for every application stop on the next request.
- **Delete the OAuth client.** Its tokens are destroyed. Every user must approve again
  after you register the client again.

There is no way to revoke one token while leaving the rest alone. Changing a password
does not invalidate tokens. If you believe one token has leaked, disable its client.

## 10. Known limits

- **Deprovisioning does not propagate.** When someone is removed at your identity
  provider, their OrangeHRM account and tokens stay valid until an administrator
  disables them.
- **OpenID sign-in can approve an assistant.** See section 1.
- **No rate limit in the application.** Use the proxy (section 2).
- **No audit viewer and no retention job.** See section 8.
- **Tool descriptions come from the release package.** A hosted instance installed from
  source must generate `build/orangehrm-v2.json` itself, with
  `php devTools/core/console.php generate-open-api-doc`.
- **Write tools are not built in this release.** They come later, with their own
  confirmation and audit rules.
