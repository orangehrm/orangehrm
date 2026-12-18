# MCP plugin: fixes made on branch `mcp`

_As of 2026-12-14, commit `718a67916`. Item IDs (M-nn, R-nn) refer to
[`MVP-RELEASE-PATH.md`](MVP-RELEASE-PATH.md) and [`REVIEW-2026-09-22.md`](REVIEW-2026-09-22.md).
Commits are on top of Rajitha's `mcp` head, `7bf75906f`._

## Commits

| Commit | Summary |
|---|---|
| `fa00dfbff` | Must-do fixes M-01 to M-05 |
| `72cdf5be0` | Consent is POST-only, with a session-bound nonce (M-07) |
| `d5be5bae6` | Several consent forms can stay open in one session |
| `fe7e8481a` | Configuration-change record and redacted failure messages (M-08, M-09, M-10) |
| `77a990121` | Client-id regression test, repair hint, tool-description check (M-02, M-11, M-12) |
| `3d7ce2a83` | No tool named in `initialize` instructions; SETUP.md corrections (M-13, M-14) |
| `718a67916` | Only served verbs get tools; configuration screen follows the server (M-15) |

## Security fixes

**Data reads (M-01, R-03).** One call could return every row of a table, because
`limit=0` meant "no limit". Reads now need a limit from 1 to 100. A result over
200 KB is refused, not truncated, so the assistant sees a clear message.

**Client identity (M-02, R-19).** An `initialize` request could name another
client, and that name replaced the OAuth client in the audit trail. The client is
now always the one the token was issued to. A test fails if the old behaviour
returns.

**Refusals are audited (M-03, R-18).** Calls for unknown tools, and calls the
policy refused, left no record. Both now write an audit row.

**Expired tokens restart discovery (M-04, R-08).** A 401 from `/api/mcp` had no
`WWW-Authenticate` pointer, so a client whose refresh had also lapsed could not
find the sign-in again. Every 401 on that path now carries the pointer.

**Discovery documents are not cached (M-05, R-10).** They are built from headers
the caller sets. A shared cache could have stored one forged response for
everyone. They are now `no-store`. The framework appends `private`, which is
harmless because `no-store` forbids storage.

**Consent cannot be forged (M-07, R-01).** Consent was a GET with
`authorized=true` in the query string, so a signed-in user who opened a crafted
link gave consent silently.
- Consent is POST-only.
- Each rendered form carries a random nonce, kept in the session. The handler
  accepts a submission only if the nonce matches an open form, and then spends
  that form's nonce. Replays are refused.
- Up to ten forms can be open per session, so a second tab does not close the
  first. A wrong value spends nothing.
- Bearer tokens are still refused at consent.

Requires architect sign-off before merge:
[`ARCHITECT-SIGNOFF-CORE-OAUTH.md`](ARCHITECT-SIGNOFF-CORE-OAUTH.md).

**Failure messages (M-08, R-24).** Internal errors used to disappear, leaving an
administrator with a correlation ID and nothing to look up. The cause is now
logged under that ID. The trace omits frame arguments, which can hold the token.
Messages are redacted for bearer tokens, long opaque strings and email addresses,
and capped at 300 characters.

**Configuration changes are recorded (M-09, R-23).** Changes to the master switch,
verb switches, roles and tool permissions were silent. Each save that changes
something now writes a row to `ohrm_mcp_config_change_log`. The row names the
actor, the changed settings, and each changed tool's before and after flags. It
is written in the same transaction as the save, so a change cannot be saved
without its record.

**Only served verbs get tools (M-15).** Write tools were built for every route,
and only the admin's switches stopped them. The factory now builds no tool for a
verb the release does not serve, so a write cannot run even with its switch on.
`ApiVerb::supported()` is the one place a verb is declared as served.

## Other fixes

- **Save is atomic (M-10).** The configuration save and its record commit together.
- **Repair hint (M-11, R-33).** A disabled module now says how to repair it, with
  the exact SQL statement.
- **Release build (M-12, R-14).** The release build generates the tool-description
  document. `mcp:doctor` now FAILs when it is missing. The doctor has five checks.
- **Instructions (M-13, R-16).** The `initialize` instructions no longer name a
  tool, so a switched-off tool can't send the assistant to a dead end.
- **SETUP.md (M-14).** Covers that an MCP token is also a REST token, how tokens
  are cut off, the audit trail after a purge, and the digest caveat. The TLS
  check is described as advisory behind a proxy.
- **Configuration screen (M-15).** Its switches, columns and warnings come from
  the server. Enabling a verb later means changing `supported()`, and the screen
  follows.

Earlier fixes on this branch, before this summary's commits: the audience gate
refuses the mobile app, applicant-authored candidate data is not readable by
default (R-04), disabling a client takes effect on the next call (R-05), cookie
sessions are refused on `/api/mcp` (R-09), the audit table has no foreign key to
the user (R-06), and the sensitivity column matches the entity (R-07).

## Verification

- Mcp suite: 198 tests, passing on PHP 7.4.
- OAuth suite: 84 tests, passing on PHP 7.4.
- Consent checked in a browser on the local instance: the older tab works after a
  newer render, a replayed submission is refused, and a crafted GET returns 405.
- The Vue client lints clean and the bundle is rebuilt.

## Not yet done

- The wrong-value and Deny cases in the browser, and the live configuration screen.
- Database tests for the transaction and the record.
- Fresh-install and upgrade runs of the migration.
- Release checklist items 2 to 6 and 9 (`mcp:doctor` on the instance, Claude Code
  end to end, the ESS check, client disable, mobile and cookie refusals, help article).
- Token scopes (R-27). Read-only tokens need an OAuth plugin change and sign-off.
- Rate limiting (R-25), audit viewer and retention (R-22), and the deferred items in
  the review.
