# Sorkos Auth

Central authentication service for Sorkos and Comasu projects.

## Configuration

Copy `app/config/local.example.php` to `app/config/local.php` and override the values needed for the environment.

Every config entry added to `app/config/config.php` or `app/config/local.example.php` must also be documented in this section.

### `app`

| Key | Purpose |
| --- | --- |
| `name` | Human-readable app name. |
| `env` | Environment label, for example `local` or `production`. |
| `debug` | Enables verbose debug output when true. Keep false in production. |
| `debug_footer` | Shows request, PHP session, pending authorize, email challenge, and auth-session lookup details in the page footer when true. Intended for local flow debugging only. |
| `timezone` | PHP timezone used for generated timestamps. |
| `base_url` | Public base URL. When it uses HTTPS, HTTP requests for the admin area are redirected to its HTTPS login. Production admin sign-in requires HTTPS. The hostname and origin also define the WebAuthn relying party. |
| `https_proxy_ips` | Exact addresses of trusted proxy peers when TLS terminates before PHP. Only list proxies that overwrite `X-Forwarded-Proto` on every request. Leave empty when PHP receives the HTTPS state directly. |
| `auth_secret` | App-wide cryptographic secret used for HMAC hashing of email login codes. Use a long random value in production. |
| `session_ttl_days` | Lifetime of a central Sorkos Auth session in days. Defaults to `30`. Set to `-1` to disable server-side expiry. The persistent browser cookie still remains subject to browser cookie limits and user deletion. |

### `db`

| Key | Purpose |
| --- | --- |
| `enabled` | Enables database-backed features when true. |
| `host` | Database host. |
| `port` | Database port. |
| `database` | Database name. |
| `username` | Database user. |
| `password` | Database password. |
| `charset` | Database charset, defaults to `utf8mb4`. |

### `tasks`

| Key | Purpose |
| --- | --- |
| `housekeeping_secret` | Secret for the scheduled cleanup endpoint. Prefer a separate long random value from `auth_secret`. |
| `email_code_retention_hours` | How long expired or consumed email login codes are retained before cleanup can delete them. |
| `authorization_code_retention_hours` | How long expired or used OAuth authorization codes are retained before cleanup can delete them. |
| `session_retention_days` | How long expired or revoked auth sessions are retained before cleanup can delete them. |

Run cleanup from cron, Windows Task Scheduler, or an external scheduler by calling:

```bash
curl -X POST https://auth.example.test/internal/cleanup \
  -H "X-Housekeeping-Secret: your-housekeeping-secret"
```

Or simply call the endpoint with appended `?secret=...`

## Direct sign-in and passkeys

Apply `sql/2026_11_28_passkeys_and_direct_login.sql` before serving the
updated application against an existing database. New installations use
`sql/schema.sql`. Set `app.base_url` to the stable, public HTTPS URL of
Sorkos Auth and enable the PHP OpenSSL extension for passkeys. For local
testing, HTTPS or HTTP on `localhost` is supported.

Deploy the repository files, including `lib/webauthn`. The runtime uses
the bundled MIT-licensed WebAuthn v2.2.0 source from
[lbuchs/WebAuthn](https://github.com/lbuchs/WebAuthn/tree/20adb4a240c3997bd8cac7dc4dde38ab0bea0ed1).
Deployments require neither Composer nor npm. Composer is used locally for tests.

`/login` signs users with existing Sorkos accounts into `/account`.
Users can add and delete passkeys under Identity after a recent sign-in.
Deleting a passkey removes its credential from Sorkos and stops new sign-ins using it. Active sessions
can be managed separately, and email remains available as a fallback.
The direct email flow expects the code in the browser that requested it.

Clients with email login enabled also offer passkeys. Passkeys use the
same account ID and authorization-code callback as email login.

## Profile pictures

For an existing database, apply
`sql/2026_11_28_user_avatars.sql`. New installations already include the table
in `sql/schema.sql`. Enable the PHP GD extension with JPEG support.

Sorkos returns a root-relative image path such as `/avatars/<key>.jpg` in
`user.avatar_url` from `POST /token` for the `profile` scope. Confidential
clients can refresh it through `POST /client/sessions/introspect` with
`include_avatar=true`. Resolve a non-null value against the Auth base URL
configured in the client before using it in an image element, for example
`new URL(avatarUrl, authBaseUrl).href`. This also handles absolute URLs for
external images. Replacing or deleting a picture disables its previous Sorkos
URL. Use the user's initial or another fallback when the API returns `null`
or an image fails to load.

## Development

Install project dependencies locally:

```bash
composer install
```

Run the test suite:

```bash
composer test
```

Live database integration tests are skipped by default because they write rows.
They use unique `pest_*` markers and clean up matching clients, users, codes,
sessions, identities, and redirect URIs after each test.

Run them only against a database where these temporary rows are acceptable:

```powershell
$env:SORKOS_LIVE_DB_TESTS='1'
vendor\bin\pest.bat tests\Integration
```
