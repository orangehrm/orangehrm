# Web server and client setup for the MCP server

_Covers the `mcp` branch as of 2026-12-15. Read [`HOSTED-SETUP.md`](HOSTED-SETUP.md)
first for what you are allowing. This guide covers the web-server rules, the
certificate, registering the OAuth client, and connecting Claude Code. It also says
which steps are only for a development machine._

## 1. Why the web server needs rules

An AI assistant finds the login server by requesting fixed paths **on the host
name itself**, not under the OrangeHRM install path. A typical hosted install lives
at `https://your-host/web/index.php` (or under another subpath). The app answers
under that path, so the host-root requests reach nothing unless the web server
forwards them.

The paths an assistant requests at the host root:

| Path | Why it is requested |
|---|---|
| `/.well-known/oauth-protected-resource` | Protected-resource metadata. The 401 from the MCP endpoint points here. |
| `/.well-known/oauth-authorization-server` | Authorization-server metadata. |
| `/authorize` and `/oauth2/authorize` | Login and consent. Some clients use the default path rather than the advertised one. |
| `/token` and `/oauth2/token` | Token exchange. |

If any of these returns 404, the assistant stops before login. Symptoms:
`mcp:doctor` reports "Assistants can find this server" as failed, and the assistant
shows "Needs authentication" or a discovery error.

On a host where OrangeHRM is at the root of the host name, these paths already reach
the app, and no rules are needed.

## 2. Web-server rules

Forward the paths to the app path. Replace `/web/index.php` with your install path
(the path that comes before `/index.php`).

### Nginx

Put these in the server block for the OrangeHRM host:

```nginx
location = /.well-known/oauth-authorization-server {
    rewrite ^ /web/index.php/.well-known/oauth-authorization-server last;
}
location = /.well-known/oauth-protected-resource {
    rewrite ^ /web/index.php/.well-known/oauth-protected-resource last;
}
location /.well-known/oauth-protected-resource/ {
    rewrite ^ /web/index.php/.well-known/oauth-protected-resource last;
}

# OAuth endpoints at the host root. A plain `rewrite` keeps the original
# REQUEST_URI, which made the app return 404 for /authorize, so these blocks
# pass the request to PHP with the app path set explicitly.
location ^~ /oauth2/ {
    include /etc/nginx/fastcgi_params;
    fastcgi_pass  php-fpm-upstream:9000;          # your PHP-FPM upstream
    fastcgi_param SCRIPT_FILENAME /var/www/html/web/index.php;   # your document root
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

Replace the three placeholders (`php-fpm-upstream`, the document root in
`SCRIPT_FILENAME`, and `/web/index.php` if your install path differs) with your values.
The `/oauth2/` and `/authorize`/`/token` blocks were tested on a development server
with this exact pattern. The discovery rewrites were tested the same way.

Check and reload:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

### Apache

Apache needs equivalent rules in the virtual host (or in an `.htaccess` file, if
`AllowOverride` permits it). The rules must reach PHP, not return a static 404. This
guide does not include a tested Apache configuration. Use `mcp:doctor` to confirm the
result, and see section 5 if a host-root path still returns Apache's default 404 page.

### Check the rules

```bash
curl -s -o /dev/null -w "%{http_code}\n" https://your-host/.well-known/oauth-protected-resource
curl -s -o /dev/null -w "%{http_code}\n" https://your-host/.well-known/oauth-authorization-server
curl -s -o /dev/null -w "%{http_code}\n" "https://your-host/authorize?response_type=code"
```

Each should return 200 (the authorize call returns the login page). A 404 means the
rule isn't reaching PHP.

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

Every check should pass. If "Assistants can find this server" fails, the rules in
section 2 are not reaching PHP. The doctor prints the rules to add.

If a rule is in place but the host-root request still returns Apache's default 404
page (with no OrangeHRM session cookie), check the following:

1. Whether a virtual host or `.htaccess` answers that path before PHP does. Search the
   Apache configuration for `well-known` and `ProxyPass`/`RewriteRule`.
2. That the deployed code matches the release, and that `routes.yaml` contains the
   `mcp_oauth_*` routes.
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

Set it in the same terminal you start `claude` from. If `claude mcp get` shows
`DEPTH_ZERO_SELF_SIGNED_CERT`, the variable isn't set in that terminal.

## 7. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| Discovery URL returns 404 on the host name | Web-server rules missing or not reaching PHP | Section 2, then section 5 |
| `invalid_client` after login | Redirect URI in the request doesn't match the registered one | Register the exact URI, including the port |
| `DEPTH_ZERO_SELF_SIGNED_CERT` | Certificate not trusted by the client | Trusted certificate (section 3), or development-only trust (section 6) |
| "Needs authentication" that never completes | Client not registered, disabled, or not flagged as AI assistant | Section 4 |
| Login page shows a fatal error about `getETagByLangCode` | Web-server user can't write to `src/cache` | Section 5, item 3 |
| `502 Bad Gateway` on a bare IP address | Nginx has no server block for that name | Use the host name, not the IP |

## 8. Development-only notes

The test setup that proved this guide used these shortcuts. None of them belong in
production:

- A self-signed wildcard certificate, trusted through `NODE_EXTRA_CA_CERTS`.
- Rules typed into a running Nginx container, which are lost on rebuild.
- A redirect URI edited directly in the database, rather than registered through the
  admin screen.
- Host names added to `/etc/hosts`, and non-standard ports (8090, 8453).
