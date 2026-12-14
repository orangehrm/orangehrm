# Architect sign-off: changes to `orangehrmCoreOAuthPlugin` (consent nonce, POST consent)

_Date: 2026-12-14. Branch `mcp`, uncommitted. Closes step 1 of the R-01 finding's
remaining work (M-07 in [`MVP-RELEASE-PATH.md`](MVP-RELEASE-PATH.md)). Decision D7
says the OAuth plugin is not changed by the MCP work, so this document is the
exception that needs your approval before merge._

## 1. Decision requested

Approve or reject the change to the consent endpoint described below. It makes three
moves:

1. Consent is accepted only as a **POST**, not a GET with `authorized` in the query string.
2. Every consent form carries a **single-use nonce** bound to the browser session. Several forms may be open at once, up to ten per session, so a second tab does not close the first.
3. Consent is still refused to any bearer-authenticated request (already approved
   2026-09-27; restated here because it is part of the same flow).

Recommendation: approve. The reasoning is in section 4. The open questions are in
section 9.

## 2. The problem being fixed

The consent step at `/oauth2/authorize/consent` used `GET` and read the decision from
the query string:

```
GET /oauth2/authorize/consent?client_id=…&redirect_uri=…&code_challenge=…&authorized=true
```

A signed-in user who opens such a link gives consent silently. No consent screen is
drawn. The authorization code goes to the client's *registered* redirect URI, which
bounds the damage, but the user never agreed to anything. The MCP review (R-01) found
this as the second half of a cross-client token problem; the first half (bearer
tokens minting consent) was closed on 2026-09-27.

## 3. Exactly what changes

| File | Change | Why |
|---|---|---|
| `config/routes.yaml` | `auth_oauth2_consent` methods `GET` → `POST` | A link cannot submit a form, so a crafted link can no longer grant consent. |
| `Controller/AuthorizationController.php` (page) | Generates a 16-byte random nonce on every render, adds it to the session's set of open forms under `oauth.consent_nonce` (bounded to the newest ten), and passes it to the Vue component as the `consent-nonce` prop. New constants `CONSENT_NONCE_ATTRIBUTE` and `MAX_OPEN_CONSENT_FORMS`. | The nonce is what the form must echo back. |
| `Controller/OAuth2/AuthorizationController.php` (handler) | New `assertConsentNonce()` called after the bearer guard and before the OAuth server is touched. Compares the submitted value with each open form's nonce using `hash_equals`. A match spends that form's nonce only. Anything else, including an empty value, throws `access_denied` "Consent form expired, start again" and spends nothing. `authorized` is read from the POST body instead of the query string. New constant `CONSENT_NONCE_FIELD = 'consent_nonce'`. | Enforces the nonce; prevents replay; a guess cannot close a form the user has open. |
| `client/src/orangehrmCoreOAuthPlugin/pages/oauth/OAuthAuthorize.vue` | Form method `GET` → `POST`. OAuth parameters now sit in the action URL's query string (built from the `params` prop). Body carries only `authorized` and `consent_nonce`. New `consentNonce` prop. | The OAuth library reads its parameters from the query string, so they must stay there; only the decision and nonce move to the body. |
| `test/Controller/OAuth2/AuthorizationControllerTest.php` | Rewritten for POST. Stateful session mock. Seven cases (section 6). | Covers the new refusals and single use. |

No change to: `ConsentGuardTrait`, `OAuthSubscriber`, cookie attributes (the
2026-09-27 architect decision keeps SameSite and the rest as they are), the token
endpoint, the OAuth server configuration, database schema, migrations, or permissions.

No new session keys beyond `oauth.consent_nonce`. No new tables.

## 4. Flow after the change

1. Client sends the user to `GET /oauth2/authorize?…` (unchanged).
2. The user signs in if needed (unchanged).
3. The page controller validates the request, generates `N`, stores `N` in the session,
   and renders the consent form. The form's action is
   `POST /oauth2/authorize/consent?<OAuth params>` with body `authorized=…&consent_nonce=N`.
4. The user clicks Allow or Deny. The browser posts the form.
5. The handler refuses any bearer request (unchanged). It then checks the posted nonce
   against the open forms, and spends the matching one. A non-matching value spends nothing.
6. On a match, it runs the unchanged OAuth server path with `authorized` read from the body.

### Why this closes the gap

- **Crafted link.** It is a GET, so it hits no route. Even as a POST it has no nonce,
  and the nonce is refused.
- **Forged form on another site.** Reading the nonce requires reading the consent page
  from a same-origin context. A cross-site page cannot read it, so it cannot submit a
  valid nonce. This holds even if a browser sends the session cookie on a cross-site POST.
- **Replay.** A form's nonce is deleted when it is used, so a captured submission
  fails the second time.
- **Guessing.** A wrong value spends nothing, so a bad submission cannot lock out a
  legitimate tab. The 128-bit values are not guessable in practice, and the set of open
  forms is capped at ten.
- **Bearer consent.** Still refused before the nonce check runs, so a token can't
  consent to itself.

## 5. Decisions for the architect

1. **Method change (GET → POST) on a public-facing endpoint.** The only caller in this
   repo is the browser page, which now posts. I searched PHP, TS, JS, Vue, YAML, JSON and
   the functional Cypress suite: nothing calls `/oauth2/authorize/consent` directly.
   External apps start at `/oauth2/authorize` and never call the consent step. Confirm
   that no external integration posts or GETs this endpoint directly.
2. **Nonce in the session, not a separate table.** It reuses `AuthUser` session
   attributes, the same mechanism as `SESSION_TIMEOUT_REDIRECT_URL`. No schema change.
   Confirm this is acceptable versus a dedicated store.
3. **A nonce per render, up to ten open forms.** Opening the consent page again adds a
   nonce and keeps the earlier ones. The oldest falls away past ten. See risk 1.
4. **OAuth parameters stay in the query string of the POST.** This is forced by the
   OAuth library, which reads parameters from the query string. The alternative (moving
   them to the body) would require changing how the library is called. Confirm the
   split is acceptable: the decision and nonce are in the body; the client identifiers
   and PKCE challenge are in the URL, as they already were.
5. **No screen row.** The review's R-01 step 3 asks for an `ohrm_screen` row so the
   "undefined screen = allow all" fallback does not apply to these controllers. Not done
   here, because the nonce closes the exposure and the row would be a separate change
   to the authorization seed data. Deferred; confirm.
6. **Deny button.** Deny is also a POST with the nonce, so it spends the nonce too. A
   cancelled consent cannot be reused.

## 6. Tests

Run on PHP 7.4 in the project container:

| Suite | Result |
|---|---|
| `OAuth` (whole plugin suite) | 83 tests, 258 assertions, OK |
| `OAuth` filter `AuthorizationControllerTest` | 7 tests, OK |
| `Mcp` | 167 tests, 3923 assertions, OK |
| `php-cs-fixer` | clean after the final run |

The seven consent cases:

1. Bearer token with correct nonce → `access_denied` (bearer guard runs first).
2. Session, no nonce posted → `access_denied`.
3. Session, wrong nonce → `access_denied`.
4. Session, no nonce ever rendered → `access_denied`.
5. Session, correct nonce → gets past the guard (asserted by the refusal message not
   being the nonce message, because the bare test request fails inside the OAuth server
   with a generic error).
6. Correct nonce posted twice → second attempt refused (single use).
7. Wrong nonce then correct nonce → correct one accepted (a wrong value spends nothing).
8. Two rendered forms: the older form still works after a newer render, and each works once.

**Gaps not covered by tests:**
- No test that `routes.yaml` accepts POST and rejects GET (router-level).
- No Vue unit test for the form's action URL and hidden inputs.
- No browser run of the full flow. The Vue bundle must be rebuilt (`yarn build`) before the
  form change takes effect in a running instance.

## 7. Risks and behaviour changes

1. **Two tabs.** Each open form keeps its own nonce, so an older tab still works after a
   newer render, up to ten open forms. A form older than the ten newest is refused with
   "Consent form expired, start again" and the user restarts the flow.
2. **Session expiry between render and submit.** The nonce is gone with the session. The
   user sees the same expiry message. The sign-in redirect logic is unchanged.
3. **Old bookmarks or cached pages.** A consent page rendered before deployment carries no
   nonce. Its submit will be refused and the user will restart. A GET to the consent URL
   now returns a method error rather than a consent.
4. **Error pages also issue a nonce.** `preRender` generates one even when the authorize
   request is invalid. The stored value is harmless and is replaced on the next render.
5. **Performance.** One `random_bytes` call and one session write per consent render. Negligible.
6. **Rollback.** Revert the five files listed in section 3. No data migration is needed,
   and stored nonces simply expire with sessions.

## 8. Findings during the work

- **Caught and fixed:** inside the OAuth2 handler the name `AuthorizationController`
  refers to the handler itself, not the page controller. The first version therefore
  referenced an undefined constant and every consent failed with `server_error`. It is
  now imported with an alias (`ConsentPageController`). The tests caught it.
- **Weak test found and strengthened:** the original "reaches the OAuth server" test accepted
  any error type other than `access_denied`, which included `server_error`. It now checks the
  nonce refusal message.
- **Refusal text read from the wrong field.** The refusal text is returned in the League
  library's `hint` field, not `error_description`, which always carries the library's generic
  access-denied sentence. The nonce tests had been checking the wrong field, so they proved less
  than they claimed. They now read `hint`, and the refusal tests assert the nonce message.
- **Earlier replay test asserted only the error type.** Both refusal paths return
  `access_denied`, so it could not tell them apart. Fixed by the same change.

## 9. Questions for sign-off

1. Approve the POST-only route and the session-bound nonce as described?
2. Approve storing the nonce as an `AuthUser` session attribute?
3. Accept up to ten open consent forms per session, each usable once?
4. Accept deferring the `ohrm_screen` row (R-01 step 3)?
5. Confirm no external integration calls the consent endpoint directly.

Once approved, the change can be committed as a single OAuth commit separate from the
MCP fixes, so it can be reverted independently.
