# Web server and client setup for the MCP server

_Covers the `mcp` branch as of 2026-12-15. Read [`HOSTED-SETUP.md`](HOSTED-SETUP.md)
first for what you are allowing. This guide covers what the web server has to do, the
certificate, registering the OAuth client, and connecting Claude Code. It also says
which steps are only for a development machine._

## 1. How an assistant finds the sign-in details

No web-server rule on the host root is needed, even when OrangeHRM is installed under
a path such as `https://your-host/web/index.php`. An assistant gets from the MCP server
URL to the login page in three requests, and OrangeHRM answers all of them itself:

| Step | Request | Answered by |
|---|---|---|
| 1 | `POST <app>/api/mcp` with no token | OrangeHRM: 401, with a pointer to step 2 |
| 2 | `GET <app>/.well-known/oauth-protected-resource` | OrangeHRM: names `<app>` as the authorization server |
| 3 | The authorization server's metadata (see below) | OrangeHRM, at the third place the assistant tries |

`<app>` is the address before `/api/mcp`, for example
`https://your-host/web/index.php`.

For step 3 the MCP authorization specification (2025-06-18 onwards) tells the
assistant to try three places, in this order, when the authorization server's address
has a path:

1. `https://your-host/.well-known/oauth-authorization-server/web/index.php`
2. `https://your-host/.well-known/openid-configuration/web/index.php`
3. `https://your-host/web/index.php/.well-known/openid-configuration`

The first two are on the host root and return 404 on a subpath install. That is
expected. The third is inside the application, and OrangeHRM serves it. Measured with
Claude Code 2.1.347 on 2026-12-15, against a host with nothing on its root: the
requests were made in exactly this order, and sign-in completed.

When OrangeHRM is installed at the root of the host name, the authorization server's
address has no path, and the assistant asks for
`https://your-host/.well-known/oauth-authorization-server`, which OrangeHRM also
serves.

Not yet measured: claude.ai and other cloud assistants. The specification requires the
same order of them, but only a public instance can confirm it.

## 2. What the web server must do

1. **Pass everything after `index.php` to OrangeHRM**, including paths that begin with
   a dot. The discovery paths contain `/.well-known/`. The `.htaccess` shipped with
   OrangeHRM blocks dot-paths and exempts `/.well-known/`; a rule of your own that
   blocks dot-paths needs the same exemption.
2. **Forward the protocol and host** when a proxy sits in front: `X-Forwarded-Proto:
   https` and the public `Host`. The documents are built from these headers.
3. **Serve HTTPS with a certificate the assistant trusts** (section 3).

Check it:

```bash
curl -s -o /dev/null -w "%{http_code}\n" https://your-host/web/index.php/.well-known/oauth-protected-resource
curl -s -o /dev/null -w "%{http_code}\n" https://your-host/web/index.php/.well-known/openid-configuration
```

Both should return 200. Apache's own 404 page here (no OrangeHRM session cookie in the
response) means a rule answered before PHP did.

## 3. Certificate

Assistants that run in the cloud, including claude.ai, require a certificate from a
public certificate authority (for example Let's Encrypt) for a public host name. A
self-signed certificate is rejected.

Claude Code runs on the user's machine. It rejects a self-signed certificate too,
unless the user trusts it (section 6, development only).

## 4. Register the OAuth client

Go to **Admin, then Configuration, then Register OAuth Client**, and set:

| Field | Value |
|---|---|
| Name | `Claude Code` (or the product) |
| Redirect URI | see below |
| Confidential | **off** (a public client: PKCE, no secret) |
| AI assistant | **on** |

The redirect URI must match exactly what the assistant sends. OrangeHRM rejects any
other value, and reports it as `invalid_client` ("Client authentication failed"). The
full list of published values is in `HOSTED-SETUP.md` (Redirect URIs by product).

Claude Code signs in through a local callback. For this, register:

```
http://localhost:<port>/callback
```

and fix the port when you connect (section 6). A random port won't match a registered
value.

Do not register the same client for more than one product. The administrator can
disable a client without deleting it.

## 5. Verify the server before connecting a client

```bash
php web/bin/console mcp:doctor --host https://your-host/web/index.php/api/mcp
```

Pass the MCP server URL, not the bare host. The "Assistants can find this server"
check follows the three steps in section 1 and passes as soon as one of the places in
step 3 answers. The same check runs on the MCP Configuration screen.

If it fails, check the following:

1. Whether a virtual host or `.htaccess` rule answers the path before PHP does. Search
   the web-server configuration for `well-known`, `RedirectMatch` and `RewriteRule`.
2. That the deployed code matches the release, and that `routes.yaml` contains the
   `mcp_oauth_*` and `mcp_openid_configuration` routes.
3. That the cache is clear, and that the web-server user can write to `src/cache`,
   `src/log` and `src/config`. Run `cache:clear` as the web-server user, for example
   `sudo -u apache php bin/console cache:clear`.

## 6. Connect Claude Code

```bash
claude mcp add --transport http --client-id <CLIENT_ID> --callback-port <PORT> orangehrm https://your-host/web/index.php/api/mcp
```

- `<CLIENT_ID>` is the client ID from the admin screen.
- `<PORT>` is the port in the registered redirect URI (`http://localhost:<PORT>/callback`).
- Sign in with `/mcp` inside Claude Code, and choose the server.

Check the saved entry with `claude mcp get orangehrm`. The `callbackPort` appears in
the configuration file (`~/.claude.json`), under the project's `mcpServers`.

### Development only: a self-signed certificate

A development certificate can be trusted for Claude Code only, by pointing Node at it.
Do not use this on a production host or on a shared machine.

```bash
export NODE_EXTRA_CA_CERTS=/path/to/the-dev-ca-or-cert.pem
```

Set it in the same terminal you start `claude` from, before starting it. If Claude Code
shows `DEPTH_ZERO_SELF_SIGNED_CERT` or "self signed certificate", the variable isn't
set in that terminal.

## 7. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| A discovery URL under the install path returns 404 | A web-server rule answers before PHP, or the release is older than this guide | Section 2, then section 5 |
| `invalid_client` after login | Redirect URI in the request doesn't match the registered one | Register the exact URI, including the port |
| `DEPTH_ZERO_SELF_SIGNED_CERT` | Certificate not trusted by the client | Trusted certificate (section 3), or development-only trust (section 6) |
| "Needs authentication" that never completes | Client not registered, disabled, or not flagged as AI assistant | Section 4 |
| The assistant asks for `/authorize` or `/register` on the host root | It found no metadata and fell back to defaults: an older client, or step 3 of section 1 is failing | Section 5, or section 8 for an older client |
| Login page shows a fatal error about `getETagByLangCode` | Web-server user can't write to `src/cache` | Section 5, item 3 |
| `502 Bad Gateway` on a bare IP address | Nginx has no server block for that name | Use the host name, not the IP |

## 8. Older clients: rules on the host root

A client written against the MCP specification from before 2025-06-18 does not try the
third place in section 1. It asks the host root for
`/.well-known/oauth-authorization-server`, and falls back to `/authorize`, `/token` and
`/register` there. Only such a client needs the rules below, and only on a subpath
install. Replace the three placeholders (`php-fpm-upstream`, the document root in
`SCRIPT_FILENAME`, and `/web/index.php`) with your values.

```nginx
location = /.well-known/oauth-authorization-server {
    rewrite ^ /web/index.php/.well-known/oauth-authorization-server last;
}
location = /.well-known/oauth-protected-resource {
    rewrite ^ /web/index.php/.well-known/oauth-protected-resource last;
}

# OAuth endpoints at the host root. A plain `rewrite` keeps the original
# REQUEST_URI, which made the app return 404 for /authorize, so these blocks
# pass the request to PHP with the app path set explicitly.
location ^~ /oauth2/ {
    include /etc/nginx/fastcgi_params;
    fastcgi_pass  php-fpm-upstream:9000;
    fastcgi_param SCRIPT_FILENAME /var/www/html/web/index.php;
    fastcgi_param SCRIPT_NAME /web/index.php;
    fastcgi_param PATH_INFO $uri;
    fastcgi_param REQUEST_URI /web/index.php$uri$is_args$args;
}
location = /authorize {
    include /etc/nginx/fastcgi_params;
    fastcgi_pass  php-fpm-upstream:9000;
    fastcgi_param SCRIPT_FILENAME /var/www/html/web/index.php;
    fastcgi_param SCRIPT_NAME /web/index.php;
    fastcgi_param PATH_INFO /oauth2/authorize;
    fastcgi_param REQUEST_URI /web/index.php/oauth2/authorize$is_args$args;
}
location = /token {
    include /etc/nginx/fastcgi_params;
    fastcgi_pass  php-fpm-upstream:9000;
    fastcgi_param SCRIPT_FILENAME /var/www/html/web/index.php;
    fastcgi_param SCRIPT_NAME /web/index.php;
    fastcgi_param PATH_INFO /oauth2/token;
    fastcgi_param REQUEST_URI /web/index.php/oauth2/token$is_args$args;
}
```

These rules were tested with Nginx on a development server while the issuer was still
the bare host. They have not been tested against an older client, and there is no
tested Apache equivalent. Two instances on one host name cannot both own these
host-root paths.

## 9. Development-only notes

The test setup that proved this guide used these shortcuts. None of them belong in
production:

- A self-signed wildcard certificate, trusted through `NODE_EXTRA_CA_CERTS`.
- Rules typed into a running Nginx container, which are lost on rebuild.
- A redirect URI edited directly in the database, rather than registered through the
  admin screen.
- Host names added to `/etc/hosts`, and non-standard ports (8090, 8453).
