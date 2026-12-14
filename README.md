# Ledgerline

Keep your files, photos and appointments together on your own server. For
example, import a photo, locate it on your map and store its trip receipts
beside your invoices. Ledgerline is a **self-hosted personal cloud**.
See [security and release checks](SECURITY.md) and [changes](CHANGELOG.md). The browser encrypts vault
content before upload and decrypts it on an unlocked device. The server stores
ciphertext alongside account, access and operational metadata. The web client
depends on the integrity of the JavaScript served by your installation.

For a family trip, create a gallery album and share a link with relatives.
The owner chooses the included photos, expiry and download permission.
Recipients with the link and required password can view the shared selection.
They cannot edit the private library. Revocation stops future access through
the link. It cannot recall copies already saved.

For a separate business example, create invoice 1001 and export the email
draft. Open it in your mail client and check the attached PDF. Send to a test
mailbox, then mark the invoice sent in Ledgerline. Save the PDF to the local
Paperless consume folder and confirm import there. Neither generating the
draft nor saving the PDF confirms delivery.

Laravel Fortify handles account sign-in with an email address, password and
optional TOTP second factor. Choose a separate vault passphrase. Resetting the
account password cannot recover encrypted content. Keep the vault recovery
code somewhere safe, separate from the server and its backups.

> **New to the codebase?** `CLAUDE.md` is the working context + security decision
> log. This README is the maintained feature + security description. The
> machine-readable API contract is [`openapi.yaml`](openapi.yaml).

---

## Contents

- [Modules](#modules)
- [Stack](#stack)
- [Requirements](#requirements)
- [Installation](#installation-docker-compose)
- [Reverse proxy configuration](#reverse-proxy-configuration)
- [Configuration reference](#configuration-reference-environment-variables)
- [**Security — the full breakdown**](#security--the-full-breakdown)
  - [Threat model: what the server can and cannot see](#threat-model-what-the-server-can-and-cannot-see)
  - [The key model (how keys are made and used)](#the-key-model-how-keys-are-made-and-used)
  - [How data is sealed at rest (Store v3)](#how-data-is-sealed-at-rest-store-v3)
  - [Crypto contract: suite envelope, canonical JSON, Padmé](#crypto-contract-suite-envelope-canonical-json-padmé)
  - [Post-quantum hybrid KEM (sharing + identity)](#post-quantum-hybrid-kem-sharing--identity)
  - [Cross-user sharing (vaults & folders)](#cross-user-sharing-vaults--folders)
  - [Public share links](#public-share-links)
  - [Passkeys / WebAuthn](#passkeys--webauthn)
  - [Browser extension](#browser-extension)
  - [Authentication & device tokens](#authentication--device-tokens)
  - [Audit logging](#audit-logging)
  - [Laravel Cloud](#laravel-cloud)
  - [Backups](#backups)
  - [Deletion & crypto-shred](#deletion--crypto-shred)
  - [Transport, headers, SSRF](#transport-headers-ssrf)
  - [Residual metadata leakage (honest)](#residual-metadata-leakage-honest)
  - [Supply chain & static analysis](#supply-chain--static-analysis)
- [API](#api)
- [Development workflow](#development-workflow)
- [License](#license)

---

## Modules

Admins have all modules. An explicit personal list wins over every group
(e.g. Notes alone). Otherwise memberships combine (Files plus Calendar
grants both). An unrestricted group or no group grants all modules.


- **Dashboard** combines upcoming tasks, birthdays, health readings, photos and
  recent notes from stores decrypted in the browser.
- **Gallery** organizes photos and videos into albums and a timeline. The
  browser generates previews and perceptual hashes for media it can decode.
  HEIC and HEIF stills use a local libheif worker when native decoding fails.
  For previously failed previews, use Retry in Activity. The browser reads the
  encrypted original again and preserves the paired motion clip. For existing
  previews with missing GPS, camera or capture time, choose Read HEIC metadata
  again in Activity. Manual date and location edits are preserved.
  The photo panel estimates the nearest settlement within 30 km from a bundled
  [GeoNames](https://www.geonames.org/) extract ([CC BY 4.0](https://creativecommons.org/licenses/by/4.0/)).
  No coordinates leave the device for this lookup. The gallery preview itself
  requests OpenStreetMap tiles, exposing your IP, origin and visible area.
  The separate online search sends your query to Photon. Open the preview to view the map. Choose Set location to adjust the pin.
  Scan faces in a single photo from its info panel. Use People to scan existing pictures or enable face scans after uploads
  in Jobs for the current page. The browser groups similar faces across
  pictures, encrypts crops and descriptors and preserves manual assignments.
  Check suggestions before naming people. Detection uses a video poster frame,
  not every frame. Keep the gallery open and unlocked during processing.
  Type a query and choose Search image content to rank local thumbnails with
  [CLIP](https://huggingface.co/Xenova/clip-vit-base-patch32). English terms
  work best. The first request loads about 185 MB from the app origin.
  The browser keeps search vectors in memory until lock or navigation.
  Devices without WebGPU can use WebAssembly.
- **Files** provides folders, version history, quotas, internal folder sharing
  and public links. Files and finance receipts share browser text extraction.
  PDF.js reads text on each page. Tesseract recognizes English and German
  in images and scanned pages. Split PDFs exceeding 300 pages, 30 pages
  requiring OCR or two million extracted characters. Check the result before
  using recognized amounts. For Paperless, choose the local consume folder
  in the save dialog or move the downloaded document there. This explicit
  export creates a plaintext copy outside the vault.
- **Notes, Todos and Bookmarks** keep content in separate encrypted stores.
  Markdown rendering and search run locally.
- **Passwords** supports shared vaults, version history, passkeys, TOTP,
  password generation, strength checks, import and export. To check for
  breaches, select a local file with one `SHA1:count` entry per line.
  Results reflect the coverage and date of that file. Passwords, hash prefixes
  and site domains stay local during the check.
- **Contacts** supports vCards, encrypted avatars and links to people in the
  gallery. The client calculates birthdays from unlocked contacts. No birthday
  list is sent to the notification service.
- **Calendar** stores events and calendars in the vault. Import a local
  `.ics` file into a chosen editable calendar. Confirm updates to matching
  UIDs on repeat import. Omitted events remain. To replace a feed, refresh
  its existing subscription instead. Remote subscription
  URLs are disabled. Import school holidays from a local calendar file.
  Reminders are local by default. Opting into notifications while the app is
  closed shares distinct UTC delivery minutes for the next 60 days.
- **Explore** combines photos with recorded or imported GPS tracks.
  Explore, Gallery photo previews and the location picker automatically
  load OpenStreetMap tiles. The provider receives the IP address, origin
  and visible tile area, which can reveal a photo location. Photos, tracks
  and markers stay local. Bundled outlines and a coordinate grid provide
  a fallback when tiles cannot load. Enter searches tracks and coordinates locally. Only the separate
  online place search sends the typed query, IP address and site origin to
  [Photon](https://github.com/komoot/photon) by komoot. The public service is
  for occasional use. Routing remains local.
- **Finance** keeps invoices, receipts, payment methods and bank transactions
  encrypted. Company details and the invoice logo live in the encrypted
  `company` store. The browser handles PDF generation, invoice numbering,
  XML import and export, receipt OCR, MT940 and CSV parsing, payment matching
  and VAT summaries. Review extracted values, matches and invoice numbers
  before issuing documents. Download an `.eml` draft with the PDF attached,
  send it in your mail client and mark the invoice as sent. Server OCR,
  invoice delivery over SMTP and Paperless synchronization are disabled.
- **Mail archive** accepts local `.eml` files up to 32 MiB each. The browser
  encrypts messages before upload and handles OpenPGP and S/MIME locally.
  Archive actions leave the original mailbox unchanged. There is no server
  IMAP synchronization. The sandboxed message view blocks scripts and remote images.
  Read and unread flags live in the encrypted mailstate store.
- **Health** tracks measurements including weight, blood pressure, pulse and
  glucose with charts and local export.
- **Profile** stores the profile picture in the encrypted `profile` store.
  Account details needed for sign-in and administration remain visible.
- **Backups** cover the database and encrypted blobs. See [Backups](#backups)
  for destination layout, archive encryption and recovery.
- **Browser extension** supports password autofill, bookmarks and passkeys
  in Chromium browsers.

---

## Stack

| Component     | Version        | Notes                                                   |
| ------------- | -------------- | ------------------------------------------------------- |
| PHP           | 8.5            | `declare(strict_types=1)`, full type hints, PHPStan L10 |
| Laravel       | 13.x           | Framework (`composer.json` requires `^13.8`)            |
| PostgreSQL    | 18 (pgvector)  | Application database                                    |
| Valkey        | 8.x            | Cache, session, queue (Redis-compatible, `predis`)      |
| Node.js       | 24 LTS / Vite 8 / Tailwind 4 | Asset build                               |
| Alpine.js     | 3.x (modular)  | `resources/js/app.js` + `shared/*` + `components/*`     |
| libsodium     | wrappers-sumo  | Symmetric client crypto (`resources/js/vault.js`)       |
| @noble/post-quantum + @noble/hashes | pinned | ML-KEM-768 + HKDF (PQ-hybrid KEM)          |
| Laravel Fortify | 1.x          | First-party auth (email+password, TOTP 2FA, reset/verify) |
| Laravel Sanctum | 4.x          | Bearer tokens for the mobile/CLI/extension API          |

---

## Requirements

Ledgerline is designed to run as a Docker Compose stack. To operate it you need:

| Requirement | Version / notes |
| --- | --- |
| **Docker + Docker Compose** | Compose v2 (the `docker compose` plugin). The production image is built locally from the repo `Dockerfile`. |
| **PostgreSQL 18** | The bundled `db` service uses `pgvector/pgvector:pg18`. |
| **Valkey 8** | Provided by the bundled `valkey` service. Redis-protocol compatible; used for cache, session and queue via the pure-PHP `predis` client (no `phpredis` extension needed). |
| **(No external identity provider)** | Authentication is first-party (Laravel Fortify): e-mail + password with optional TOTP 2FA. The first user is bootstrapped with `php artisan user:set-password` (mail-independent). An SMTP server is optional (configured in-app; used for password reset / verification / invite links) — without it, `user:set-password` and admin-generated invite links are the account-provisioning paths. |
| **Object storage (optional but recommended)** | An S3-compatible bucket (Amazon S3, Cloudflare R2, Backblaze B2, Hetzner Object Storage, MinIO, …) for the private `files` blob disk. If omitted, blobs are stored on the local `app-storage` volume. |
| **A TLS-terminating reverse proxy** | Production expects **Caddy on the host** (or any equivalent) in front of the app, which binds to `127.0.0.1:${APP_PORT}` only. The proxy terminates TLS 1.3 and forwards `X-Forwarded-*`. Secure cookies + HSTS are emitted when `SESSION_SECURE_COOKIE=true`. |
| **Node.js 24 LTS** | Only for local (non-Docker) development / building assets. In the Docker build, assets are compiled in a Node 24 stage automatically. |

---

## Installation (Docker Compose)

### 1. Clone and prepare the environment file

Choose the approved tag from [Releases](https://github.com/MalteKiefer/Ledgerline/releases).
The example uses the released v2.0.0 baseline. Changes listed as unreleased
require their own approved build.

```bash
git clone --branch v2.0.0 https://github.com/MalteKiefer/Ledgerline.git ledgerline && cd ledgerline
cp .env.docker.example .env
```

`.env` is read both by `docker compose` (for `${...}` interpolation) and by the
app containers (via `env_file`), so a single file configures the whole stack.
See [Configuration reference](#configuration-reference-environment-variables) for
every variable.

### 2. Generate the application key

```bash
docker compose run --rm app php artisan key:generate --show
```

Copy the printed `base64:…` value into `APP_KEY` in `.env`. This key encrypts
sessions and a few non-content server-side values; **it never encrypts the user
vault** (that is derived client-side from the vault passphrase).

### 3. Set the required secrets

At minimum, fill these in `.env`:

- `DB_PASSWORD` and `REDIS_PASSWORD` (both **required**) — datastore credentials.
  These are delivered to the `db`/`valkey` containers as mounted secret files, so
  they never appear in `docker inspect` or `/proc/<pid>/environ`.
- `APP_URL` — your public HTTPS URL (e.g. `https://cloud.example.com`).
- `TRUSTED_PROXIES` — the private range(s) your host proxy reaches the container
  over. **Never `*`** in production behind a shared network.

### 4. Choose your blob storage

- **Local (default):** leave `FILES_DISK=local` — uploads land in the
  `app-storage` volume. Simplest, no external dependency.
- **S3-compatible:** set `FILES_DISK=files` (Docker) / `FILES_DISK=files` and fill
  the `FILES_S3_*` block (`FILES_S3_KEY`, `FILES_S3_SECRET`, `FILES_S3_BUCKET`,
  `FILES_S3_REGION`, `FILES_S3_ENDPOINT`, `FILES_S3_USE_PATH_STYLE`). The bucket is
  private; the app streams every byte behind auth. All stored bytes are already
  client-side ciphertext.

### 5. Build and start the stack

```bash
docker compose build
docker compose up -d          # starts app + worker + scheduler + db + valkey
```

The `app` service runs database migrations and cache warm-up automatically on
start (isolated behind a lock so `worker`/`scheduler` skip it). No manual
`php artisan migrate` step is required. Core services:

- **`app`** — nginx + php-fpm, serves the UI and API on `:8080` (mapped to
  `127.0.0.1:${APP_PORT}`), runs migrations + `optimize` on boot.
- **`worker`** — `queue:work` for server jobs including backups. Private media processing runs on the unlocked device. Scale it:
  `docker compose up -d --scale worker=10`.
- **`scheduler`** — `schedule:work` (orphan sweeps, token pruning, backups).
- **`db`** — PostgreSQL 18 + pgvector.
- **`valkey`** — cache / session / queue.

### 6. Create the first (admin) user

Authentication is first-party, so there is no external IdP to configure. After
the stack is up (step 5), create the initial admin account from the CLI — this
works with or without SMTP configured:

```bash
docker compose exec app php artisan user:set-password owner@example.com --admin
```

The lowest-id user is the workspace admin (`users.role = admin`, a non-fillable
privilege boundary); admins manage other users, per-user quota/device caps,
groups, and workspace settings in the UI. Additional users are created by an
admin (temporary password or a copy-/mail-able invite link with a chosen expiry).
**Optional self-registration** is off by default (`allow_registration`); when
enabled, new users are always `role = user` and go through e-mail verification.
SMTP is configured **in-app** (Notifications settings) and, when present, powers
password reset / verification / invite mails via the same transport as the other
notifications; the `MAIL_MAILER=log` default is fine for a mail-less install.

### 7. Put a reverse proxy in front (TLS)

The app binds to `127.0.0.1:${APP_PORT}` (default `8300`). Put a TLS-terminating
reverse proxy on the host in front of it; keep `SESSION_SECURE_COOKIE=true` so
Secure cookies + HSTS are emitted. Copy-ready, hardened configs for **Caddy,
nginx, Apache, Traefik and lighttpd** are in
[Reverse proxy configuration](#reverse-proxy-configuration) below.

### 8. Verify

```bash
docker compose ps                              # every service healthy
curl -fsS https://cloud.example.com/up         # → 200
```

Then open `APP_URL`, sign in with the e-mail + password you set in step 6, and
create your vault passphrase (store the one-time recovery key safely). The vault
passphrase is separate from your login and never leaves your browser.

### Local development (without Docker)

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
# configure DB_*, REDIS_*, and the "files" S3 disk (MinIO locally)
php artisan migrate
php artisan user:set-password you@example.com --admin   # first user
npm run dev            # or: npm run build   (+ npm run build:ext for the extension)
php artisan serve
```

---

## Reverse proxy configuration

Ledgerline listens on `127.0.0.1:8300` (`APP_PORT`) with **plain HTTP** — a
TLS-terminating reverse proxy on the host is mandatory in production. All examples
below assume the app at `127.0.0.1:8300` and the domain `cloud.example.com`; adjust
both. They cover the proxy's only three jobs — **terminate TLS, forward the client
headers, allow the upload size** — and deliberately leave the security headers to
the app.

**Shared rules (all proxies):**

- **Forwarded headers.** Pass `Host`, `X-Forwarded-For` and `X-Forwarded-Proto` so
  the app builds correct URLs and logs the real client IP.
- **`TRUSTED_PROXIES`.** Set it in `.env` to the address the proxy connects *from*.
  On a Docker install the app sees the request arriving from the Docker bridge
  gateway, so use that private subnet (e.g. `172.16.0.0/12`), **never `*`** — a
  wildcard lets a remote client forge `X-Forwarded-For` and spoof its source IP.
- **Upload size.** The image allows a **560 MiB** body (`NGINX_CLIENT_MAX_BODY_SIZE=560M`,
  `PHP_POST_MAX_SIZE=550M`). Set the proxy's limit to match; raise all three together
  for larger uploads.
- **Don't re-add security headers.** The app emits CSP, HSTS, `X-Frame-Options`,
  `Referrer-Policy`, COOP and `Permissions-Policy` itself
  (`app/Http/Middleware/SecurityHeaders.php`). Duplicating them at the proxy can
  conflict — keep the proxy to TLS + forwarding + body size.
- **Verify** after a reload: `curl -fsS https://cloud.example.com/up` → `200`.

### Caddy (recommended — automatic TLS, minimal surface)

`/etc/caddy/Caddyfile`:

```caddy
cloud.example.com {
	# Match the app's 560 MiB upload limit; Caddy streams the body.
	request_body {
		max_size 560MB
	}

	reverse_proxy 127.0.0.1:8300 {
		# Caddy forwards Host + X-Forwarded-For automatically; make the scheme explicit.
		header_up X-Forwarded-Proto {scheme}
	}

	# TLS 1.3 only. Caddy provisions the Let's Encrypt cert and staples OCSP itself.
	tls {
		protocols tls1.3
	}

	# The app sets CSP/HSTS/etc.; just drop the Server banner.
	header -Server

	encode zstd gzip
}
```

Caddy auto-redirects HTTP→HTTPS and renews certificates. Reload: `caddy reload --config /etc/caddy/Caddyfile`.

### nginx

`/etc/nginx/conf.d/ledgerline.conf` (certs e.g. from certbot):

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name cloud.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name cloud.example.com;

    ssl_certificate         /etc/letsencrypt/live/cloud.example.com/fullchain.pem;
    ssl_certificate_key     /etc/letsencrypt/live/cloud.example.com/privkey.pem;
    ssl_trusted_certificate /etc/letsencrypt/live/cloud.example.com/chain.pem;

    # TLS hardening
    ssl_protocols             TLSv1.3 TLSv1.2;
    ssl_prefer_server_ciphers off;
    ssl_ciphers               ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384;
    ssl_session_cache         shared:MozSSL:10m;
    ssl_session_timeout       1d;
    ssl_session_tickets       off;
    ssl_stapling              on;
    ssl_stapling_verify       on;

    # Match the app's upload limit; stream large uploads instead of buffering to disk.
    client_max_body_size   560M;
    proxy_request_buffering off;
    proxy_read_timeout     300s;

    location / {
        proxy_pass         http://127.0.0.1:8300;
        proxy_http_version 1.1;
        proxy_set_header   Host              $host;
        proxy_set_header   X-Real-IP         $remote_addr;
        proxy_set_header   X-Forwarded-For   $proxy_add_x_forwarded_for;
        proxy_set_header   X-Forwarded-Proto $scheme;
        proxy_set_header   X-Forwarded-Host  $host;
    }
}
```

Test + reload: `nginx -t && systemctl reload nginx`.

### Apache (httpd)

Enable the modules once: `a2enmod proxy proxy_http ssl headers socache_shmcb` (Debian/Ubuntu). Add `SSLStaplingCache "shmcb:logs/ssl_stapling(32768)"` to the global SSL config for OCSP stapling.

`/etc/apache2/sites-available/ledgerline.conf`:

```apache
<VirtualHost *:80>
    ServerName cloud.example.com
    Redirect permanent / https://cloud.example.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName cloud.example.com

    SSLEngine on
    SSLCertificateFile    /etc/letsencrypt/live/cloud.example.com/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/cloud.example.com/privkey.pem

    # TLS hardening
    SSLProtocol         -all +TLSv1.3 +TLSv1.2
    SSLHonorCipherOrder off
    SSLUseStapling      on
    SSLSessionTickets   off

    # 560 MiB upload limit (bytes).
    LimitRequestBody    587202560

    ProxyPreserveHost   On
    ProxyPass           / http://127.0.0.1:8300/ timeout=300
    ProxyPassReverse    / http://127.0.0.1:8300/
    RequestHeader set   X-Forwarded-Proto "https"
    RequestHeader set   X-Forwarded-Port  "443"
</VirtualHost>
```

`mod_proxy` sets `X-Forwarded-For`/`X-Forwarded-Host` automatically. Enable + reload: `a2ensite ledgerline && apache2ctl configtest && systemctl reload apache2`.

### Traefik (v3)

Static config `/etc/traefik/traefik.yml`:

```yaml
entryPoints:
  web:
    address: ":80"
    http:
      redirections:
        entryPoint: { to: websecure, scheme: https }
  websecure:
    address: ":443"
    transport:
      respondingTimeouts: { readTimeout: 300s }

certificatesResolvers:
  le:
    acme:
      email: you@example.com
      storage: /etc/traefik/acme.json
      tlsChallenge: {}

providers:
  file:
    filename: /etc/traefik/dynamic/ledgerline.yml

tls:
  options:
    modern:
      minVersion: VersionTLS13
```

Dynamic config `/etc/traefik/dynamic/ledgerline.yml`:

```yaml
http:
  routers:
    ledgerline:
      rule: "Host(`cloud.example.com`)"
      entryPoints: [websecure]
      service: ledgerline
      tls:
        certResolver: le
        options: modern
  services:
    ledgerline:
      loadBalancer:
        passHostHeader: true
        servers:
          - url: "http://127.0.0.1:8300"
```

Traefik forwards the `X-Forwarded-*` headers and streams request bodies (no size cap) by default. If Traefik runs **in Docker**, it cannot reach the host's `127.0.0.1:8300` — either run it on the host network, target `host.docker.internal:8300`, or drop the app's `127.0.0.1` port bind and route Traefik to the `app` service on the compose network with a `docker` provider + labels.

### lighttpd

Enable the modules (`lighttpd-enable-mod proxy` + TLS), then `/etc/lighttpd/conf-available/50-ledgerline.conf`:

```lighttpd
server.modules += ( "mod_proxy", "mod_openssl", "mod_setenv" )

# 560 MiB upload limit — this value is in KiB.
server.max-request-size = 573440

$SERVER["socket"] == ":443" {
    ssl.engine  = "enable"
    ssl.pemfile = "/etc/letsencrypt/live/cloud.example.com/fullchain.pem"
    ssl.privkey = "/etc/letsencrypt/live/cloud.example.com/privkey.pem"
    ssl.openssl.ssl-conf-cmd = ( "MinProtocol" => "TLSv1.3" )

    proxy.server = ( "" => ( ( "host" => "127.0.0.1", "port" => 8300 ) ) )
    proxy.header = ( "https-remap" => "enable" )
    setenv.add-request-header = ( "X-Forwarded-Proto" => "https" )
}

# HTTP → HTTPS
$HTTP["scheme"] == "http" {
    url.redirect = ( "" => "https://${url.authority}${url.path}${qsa}" )
}
```

lighttpd 1.4.46+ `mod_proxy` forwards `X-Forwarded-For` automatically; `server.max-request-size` is in **KiB**. Reload: `systemctl reload lighttpd`.

---

## Configuration reference (environment variables)

Every variable below is read by the application. Names, defaults and required
flags are derived directly from `config/*.php` (`env('NAME', default)`) and the
`.env.example` / `.env.docker.example` files. Where a value is **required**, the
stack will not function without it; everything else has a working default.

> **Note — not everything is an env var.** A few security-relevant settings are
> **admin-configurable in the database** (workspace Settings UI), *not* through
> the environment: trusted-device vault-remember days (default **7**),
> vault idle-lock minutes (default **10**), and the maximum connected
> devices per user (overrides `PAIRING_MAX_DEVICES` at runtime; default falls back
> to `PAIRING_MAX_DEVICES`). They are listed here for completeness but are set in
> the UI, not `.env`.

### Application

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `APP_NAME` | Display name of the instance. | `Laravel` (`.env` ships `Ledgerline`) | no |
| `APP_ENV` | Environment. Use `production` in prod, `local` for dev. | `production` | no |
| `APP_KEY` | Laravel app key (`php artisan key:generate --show`). Encrypts sessions + a few server-side non-content values; **never** the user vault. | — | **yes** |
| `APP_DEBUG` | Debug pages (leak stack traces, env, config). Keep `false` in prod. | `false` | no |
| `APP_URL` | Public URL; must be HTTPS in production. | `http://localhost` | **yes** (prod) |
| `APP_VERSION` | Reported app version. | `2.0.0` (repo value) | no |
| `APP_LOCALE` | Default UI locale (`en`, `de`, `ru`). | `en` | no |
| `APP_FALLBACK_LOCALE` | Locale used when a key is missing. | `en` | no |
| `APP_FAKER_LOCALE` | Faker locale (dev/tests only). | `en_US` | no |
| `APP_MAINTENANCE_DRIVER` | Maintenance-mode driver. | `file` | no |
| `LOG_CHANNEL` | Log channel (`stack` locally, `stderr` in Docker). | `stack` | no |
| `LOG_LEVEL` | Minimum log level. | `debug` (`.env.docker.example`: `warning`) | no |

### Database (PostgreSQL / pgvector)

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `DB_CONNECTION` | Must be `pgsql` (PostgreSQL only). | `pgsql` | no |
| `DB_HOST` | Database host (`db` in Docker). | `127.0.0.1` | no |
| `DB_PORT` | Database port. | `5432` | no |
| `DB_DATABASE` | Database name. | `ledgerline` | no |
| `DB_USERNAME` | Database user. | `ledgerline` | no |
| `DB_PASSWORD` | Database password (mounted as a Docker secret file in compose). | — | **yes** |

### Cache / queue / session (Valkey)

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `REDIS_CLIENT` | Client library — `predis` (pure PHP, no C extension). | `predis` | no |
| `REDIS_HOST` | Valkey host (`valkey` in Docker). | `127.0.0.1` | no |
| `REDIS_PORT` | Valkey port. | `6379` | no |
| `REDIS_PASSWORD` | Valkey password (mounted as a Docker secret file in compose). | — | **yes** (Docker) |
| `CACHE_STORE` | Cache backend. | `redis` | no |
| `SESSION_DRIVER` | Session store. | `redis` | no |
| `SESSION_LIFETIME` | Session lifetime (minutes). | `120` | no |
| `SESSION_ENCRYPT` | Encrypt session payloads. | `true` | no |
| `SESSION_SECURE_COOKIE` | Emit Secure cookies + HSTS. Set `true` behind TLS. | `true` when `APP_ENV=production` | no |
| `QUEUE_CONNECTION` | Queue backend. | `redis` | no |
| `REDIS_QUEUE_RETRY_AFTER` | Retry window (s); keep above the worker `--timeout`. | `3900` | no |

### Object storage / blob disk

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `FILESYSTEM_DISK` | Default Laravel disk. | `local` | no |
| `FILES_DISK` | Disk used for the blob store. `local` (volume) or `files` (S3). | `files` (config) / `local` (`.env` examples) | no |
| `FILES_S3_KEY` | S3 access key id (falls back to `AWS_ACCESS_KEY_ID`). | — | if `FILES_DISK=files` |
| `FILES_S3_SECRET` | S3 secret (or `FILES_S3_SECRET_FILE`; falls back to `AWS_SECRET_ACCESS_KEY`). | — | if `FILES_DISK=files` |
| `FILES_S3_REGION` | S3 region. | `auto` (config) / `us-east-1` (`.env`) | no |
| `FILES_S3_BUCKET` | Private bucket name. | — (falls back to `AWS_BUCKET`) | if `FILES_DISK=files` |
| `FILES_S3_ENDPOINT` | S3 endpoint (for R2/B2/MinIO/Hetzner). | — (falls back to `AWS_ENDPOINT`) | provider-dependent |
| `FILES_S3_USE_PATH_STYLE` | Path-style addressing (`true` for MinIO; `false` for virtual-hosted). | `true` | no |
| `FILES_S3_CHECKSUM_CALCULATION` | `x-amz-checksum-*` behaviour; `when_required` for B2/Hetzner/older MinIO. | `when_required` | no |
| `FILES_S3_CHECKSUM_VALIDATION` | Response checksum validation. | `when_required` | no |
| `FILES_S3_RETRY_MODE` | AWS SDK retry mode (transient multipart 5xx). | `standard` | no |
| `FILES_S3_MAX_ATTEMPTS` | Max retry attempts. | `8` | no |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_DEFAULT_REGION` / `AWS_BUCKET` / `AWS_ENDPOINT` / `AWS_USE_PATH_STYLE_ENDPOINT` / `AWS_URL` | Generic `s3` disk credentials; the `FILES_S3_*` block falls back to these. | — | no |
| `AWS_EC2_METADATA_DISABLED` | `true` — always pass explicit S3 keys; skip the IMDS probe (set in compose). | `true` (compose) | no |

### Authentication (first-party — Laravel Fortify)

Authentication is first-party; there are **no auth env vars to set**. Accounts are
provisioned with `php artisan user:set-password {email} [--admin]` and managed in
the UI (roles, per-user quota/device caps, groups). Self-registration and the
password floor are workspace/framework settings, not env:

| Setting | Purpose | Default |
| --- | --- | --- |
| `app_settings.allow_registration` (UI) | Allow public self-registration (with e-mail verification). Off = admins create users. | `false` |
| `users.role` (`admin`/`user`, not fillable) | Admin manages users, limits, groups, workspace settings. Lowest-id user is admin after migration. | first user = `admin` |
| Password policy | `Password::min(12)`, hashed with Argon2id (`HASH_DRIVER`). | 12-char min |
| TOTP 2FA + recovery codes | Optional per-user, confirm-flow (Fortify `two_factor_*`). | opt-in |
| SMTP | Configured in-app (Notifications settings) for reset/verify/invite mail. Absent → use `user:set-password` / invite links. | mail off |

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `TRUSTED_PROXIES` | Private range(s) the host reverse-proxy uses. **Never `*`** in production — it lets a remote client forge `X-Forwarded-For` and spoof its source IP. | none | recommended |

### Device tokens (mobile / CLI / extension)

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `SANCTUM_EXPIRATION` | Absolute device-token lifetime (minutes). | `259200` (180 days) | no |
| `DEVICE_IDLE_DAYS` | Revoke a token unused this many days (0 disables). | `90` | no |
| `DEVICE_WIPE_GRACE_MINUTES` | Grace before a remotely-wiped token is hard-revoked. | `15` | no |
| `PAIRING_MAX_DEVICES` | Max paired devices per user (oldest revoked past the cap). Runtime override: the admin `max_connected_devices` setting. | `3` | no |
| `SANCTUM_TOKEN_PREFIX` | Optional token prefix (for secret-scanner detection). | `''` | no |

### Gallery, files, contacts, explore (quotas & limits)

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `GALLERY_FFMPEG_PATH` | Path to the `ffmpeg` binary (baked into the image). | `ffmpeg` | no |
| `EXIFTOOL_PATH` | Path to `exiftool`. | `exiftool` | no |
| `GALLERY_QUOTA_MB` | Gallery per-user quota MB (0 = unlimited). | `0` | no |
| `GALLERY_MAX_UPLOAD_MB` | Max gallery upload size. | `512` | no |
| `GALLERY_MAX_MEGAPIXELS` | Reject images above this megapixel count. | `120` | no |
| `GALLERY_BLOB_ORPHAN_GRACE_HOURS` | Grace before an unreferenced gallery blob is swept. | `24` | no |
| `GALLERY_SHARE_MAX_MANIFEST_BYTES` | Max public-share manifest size. | `16777216` | no |
| `GALLERY_SHARE_MAX_BLOBS` | Max blobs in a public share. | `16000` | no |
| `FILES_MAX_UPLOAD_MB` | Max file upload size. | `512` (`.env.example`: `FILES_MAX_UPLOAD_MB=2048`) | no |
| `FILES_QUOTA_MB` | Files per-user quota MB (0 = unlimited). | `0` | no |
| `FILES_VAULT_IDLE_MINUTES` | Fallback idle-lock minutes for the vault. | `10` | no |
| `FILES_BLOB_ORPHAN_GRACE_HOURS` | Grace before an unreferenced file blob is swept. | `24` | no |
| `CONTACTS_QUOTA_MB` | Contacts avatar quota MB (0 = unlimited). | `0` | no |
| `CONTACTS_MAX_UPLOAD_MB` | Max contact-avatar upload size. | `16` | no |
| `CONTACTS_BLOB_ORPHAN_GRACE_HOURS` | Grace before an unreferenced contact blob is swept. | `24` | no |
| `EXPLORE_QUOTA_MB` | Explore track-blob quota MB (0 = unlimited). | `0` | no |
| `EXPLORE_MAX_UPLOAD_MB` | Max explore track-file upload size. | `64` | no |
| `EXPLORE_BLOB_ORPHAN_GRACE_HOURS` | Grace before an unreferenced explore blob is swept. | `24` | no |
| `VAULT_MANIFEST_MAX_BYTES` | Max sealed-manifest size accepted server-side. | `16000000` | no |

### Backup settings

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `BACKUP_QUEUE` | Queue for backups and scheduled verification. | connection default | no |
| `BACKUP_PART_MIB` | S3 archive part size in MiB. | `32` | no |
| `BACKUP_PASSPHRASE` | Passphrase for encrypted backup archives. Keep it outside the database. Prefer a mounted secret. | — | recommended |
| `BACKUP_RECONCILE_HOURS` | Full list-and-prune vs. fast incremental delta cadence. | `24` | no |

### Server-side hashing (Argon2id)

The server hashes account passwords. Vault passphrases and public link
passwords are processed in the client.

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `HASH_DRIVER` | Hash driver. | `argon2id` | no |
| `ARGON_MEMORY` | Argon2id memory cost (KiB). | `65536` | no |
| `ARGON_TIME` | Argon2id time cost. | `4` | no |
| `ARGON_THREADS` | Argon2id threads. | `1` | no |
| `BCRYPT_ROUNDS` | bcrypt cost (only if `HASH_DRIVER=bcrypt`). | `12` | no |

### Operations, security & metrics

| Variable | Purpose | Default | Required |
| --- | --- | --- | --- |
| `OPS_METRICS_TOKEN` | Bearer for the Prometheus `/metrics` endpoint. Unset → `/metrics` returns 404. | `''` | no |
| `OPS_ERROR_ALERTS` | Send alerts on recorded server errors. | `true` | no |
| `OPS_AUDIT_RETENTION_DAYS` | Retention for the security audit log. | `365` | no |
| `OPS_ACCESS_LOG_RETENTION_DAYS` | Retention for the device access-trail log. | `30` | no |
| `OPS_BACKUP_STALE_HOURS` | Alert threshold for a stale backup. | `48` | no |
| `SECURITY_BLOCK_PRIVATE_HOSTS` | Block private, loopback and reserved outbound targets. Link-local targets are always refused. | `true` on Laravel Cloud, `false` elsewhere | no |

### Docker / compose tuning

These are consumed by `docker-compose.yml` (not the application):

| Variable | Purpose | Default |
| --- | --- | --- |
| `IMAGE_TAG` | Tag of the locally-built image. | `local` |
| `APP_PORT` | Host port the app binds to (`127.0.0.1:${APP_PORT}`). | `8300` |
| `APP_MEMORY_LIMIT` | Hard memory ceiling for the web app. | `8g` |
| `WORKER_REPLICAS` / `WORKER_MEMORY_LIMIT` / `WORKER_PHP_MEMORY` | Queue-worker scaling / memory caps. | `1` / `768m` / `512` |
| `SCHEDULER_CPU_LIMIT` / `SCHEDULER_MEMORY_LIMIT` | Scheduler limits. | `1` / `512m` |
| `NGINX_CLIENT_MAX_BODY_SIZE` | nginx upload limit (compose). | `560M` |

> **Secrets from files.** Any of `APP_KEY`, `DB_PASSWORD`, `REDIS_PASSWORD`,
> `AWS_SECRET_ACCESS_KEY`, `FILES_S3_SECRET` can be supplied via a `<KEY>_FILE`
> variable pointing at a mounted secret file instead of the plain value — then
> remove the plain value so it never lands in the container environment.

See `.env.example` (local) and `.env.docker.example` (Docker) for annotated,
copy-ready templates.

---

# Security — the full breakdown

## Threat model: what the server can and cannot see

Client encryption protects vault content against disclosure of stored data.
A copy of the database and blob disk contains encrypted records, wrapped
keys and metadata. An attacker with that copy can try passphrase guesses
offline. Use a strong, unique vault passphrase and protect the recovery code.

**The web client trusts the delivered JavaScript.** A compromised server,
build pipeline, extension or device can capture keys and plaintext during
unlock or use. TLS protects transport but cannot make a compromised origin
trustworthy. Encryption alone cannot prevent deletion, withheld updates or
rollback to an older valid snapshot.

The server handles account credentials during sign-in, session and device
authorization, access control, quotas, delivery settings and backup jobs.
See [Residual metadata leakage](#residual-metadata-leakage-honest) for what
can be inferred without opening the vault.

**Exports leave the vault.** PDFs, email drafts, calendar files, password
exports and other downloaded documents may contain plaintext. Protect local
copies and check recipients before sharing. Disabling an integration cannot
erase information already held by another service or an older backup.

### Client compatibility and operations

Deploy matching web and extension builds together on a fresh instance. No
migration or fallback reads unscoped roots. Earlier clients must implement
the scoped root contract in `openapi.yaml` before connecting. Old mail read
flags are ignored. The server validates envelope structure and public frame
lengths. Only a client holding the key can authenticate the content.

The anomaly scan now reports shrinking ciphertext as `store.size_regression`.
Padding can conceal small losses. Restore checks remain necessary. Use Bearer
authorization for metrics. Apply the updated Caddy configuration on the host,
enable encrypted sessions and review upstream logs separately. These changes
do not erase existing logs, backups or browser exports.

## The key model (how keys are made and used)

Everything hangs off one secret you know — the **vault passphrase** — which never
leaves your device.

```
passphrase ──Argon2id(ops=4, mem=256 MiB)──► KEK
                                              │ unwraps
                                              ▼
                                        Vault Key (VK, 32 bytes)   ← never leaves the client
                                        │                 │
                     wraps (secretbox)  │                 │  wraps (secretbox)
                                        ▼                 ▼
                          per-blob content keys     module/manifest seals
                          (one per file/photo)      (per-module + sharded stores)
```

Step by step:

1. **Passphrase → KEK.** In the browser, `libsodium` runs **Argon2id** with
   `ops = 4`, `mem = 256 MiB` over your passphrase to derive a Key-Encryption-Key.
2. **KEK → Vault Key (VK).** The KEK unwraps your **per-user Vault Key** — a random
   32-byte key. The VK is the root symmetric secret. **It never leaves the client**
   and is never sent to the server.
3. **VK seals everything symmetric.** Manifests/module stores are sealed with
   **XSalsa20-Poly1305 secretbox** under the VK. Each file/photo gets its own
   random **content key**; the bytes are sealed with XChaCha20-Poly1305
   **secretstream**. The client wraps each content key under the VK with
   `secretbox`. An exposed content key compromises the corresponding blob.
4. **Recovery key.** At setup a second wrap of the VK is produced under a random
   32-byte **recovery code** (shown once) hashed to derive a recovery key.
5. **Trusted-device persistence.** On a device you mark "trusted", the VK is
   wrapped with a **non-extractable AES-256-GCM key** held in IndexedDB (WebCrypto,
   fresh IV per wrap, bound to your user id) and kept for `VAULT_REMEMBER_DAYS`.
   The default is a session-only encrypted wrap. Both modes lock on idle.
   Locking clears cached access across tabs. Recovery requires setting a new
   passphrase and saving the replacement recovery code. A passphrase change
   updates the wraps and retains the underlying VK. It cannot revoke a copied VK.
6. **Identity keypair (for sharing).** Separately, each user has an asymmetric
   **hybrid identity keypair** (X25519 + ML-KEM-768) used for sharing and mail.
   Its secret halves are sealed under the VK; the public halves are published.

The heavy per-photo/-file decryption runs in a bounded **Web Worker pool**, so the
UI thread never holds the whole library and workers only ever receive a
single unwrapped content key — never the VK.

## How data is sealed at rest (Store v3)

There is **no monolith**. Each module owns its own opaque sealed store, so a write
to one module never re-seals the others.

- **Per-module stores** (`module_stores`, one row per `(user, module)`): notes,
  todos, bookmarks, contacts, invoices, passwords, health, sharing, explore,
  mailkeys, calendar, company and profile. Endpoint
  `GET/PUT /store/{module}` — read the sealed blob, decrypt + mutate client-side,
  write it back with optimistic-concurrency (version + ETag/304, 409 on conflict).
  An allow-list rejects unknown modules with 404.
- **Files** and **Gallery** use a **sharded** profile (`files_store`,
  `gallery_store`): a small sealed root pointer table + **content-addressed,
  id-bucketed shard blobs** holding the records + per-record media blobs. A record
  edit re-seals exactly one shard bucket + the tiny root — no cascade, and all
  clients agree on a record's bucket regardless of insert order.
- **Blobs** (photo/file/contact-avatar/shared-folder bytes) are separate opaque
  ciphertext objects on the `files` disk, tracked by a size ledger for quota +
  garbage collection. The server streams them raw.

The server code paths (`ModuleStoreController`, `FilesStoreController`,
`GalleryStoreController`, `BlobStoreController`) never decode or inspect the
ciphertext.

## Crypto contract: suite envelope, canonical JSON, Padmé

- **Suite envelope.** Clients check the suite identifier before opening a
  versioned manifest. The current baseline is `suite = 1`.
- **Canonical JSON.** Stable key ordering and serialization give clients
  reproducible input for shard hashes. Fresh nonces randomize encryption.
- **Padmé padding.** Padding groups nearby sizes into buckets. Padded
  manifests have a 4 KiB floor. Object counts and approximate sizes remain
  observable.

## Post-quantum hybrid KEM (sharing + identity)

Sharing and mail use hybrid key encapsulation to protect symmetric keys.

- **Algorithm.** X25519 (classical) **+** ML-KEM-768 (FIPS 203, post-quantum),
  combined with **HKDF-SHA-256** over `ss_ec ‖ ss_pq` with info
  `"ledgerline/kem/v1" ‖ context`. Confidentiality holds unless **both** primitives
  fall (a PQXDH-style hybrid). Libraries: `@noble/post-quantum` + `@noble/hashes`
  on web and extension; the native clients use their platform FIPS-203 libs.
- **Envelope.** `{ suite: 1, epk, kem_ct, c, n }` — an ephemeral X25519 public key,
  the ML-KEM ciphertext, and the wrapped payload. Fail-closed on `suite ≠ 1` or an
  authentication failure.
- **Identity secret = 64-byte seed.** The published `wrapped_mlkem_secret_key`
  stores the **64-byte FIPS-203 seed** (sealed under the VK), not the expanded
  decapsulation key. The seed is the portable canonical secret: `keygen(seed)` on
  every platform reproduces the identical keypair, so iOS
  (`PrivateKey(seedRepresentation:)`), web/noble, Go and Android interoperate. The
  dk is regenerated from the seed at decapsulate time.
- **Generated once, never regenerated.** Regenerating an identity would orphan
  every vault key already wrapped to it. This protects shared key material against
  *harvest-now-decrypt-later*.

Passkeys stay classical (P-256 / ES256) — WebAuthn relying parties don't yet
accept post-quantum COSE signature algorithms. This is an accepted, documented
deviation; it affects only the signature scheme, not confidentiality.

## Cross-user sharing (vaults & folders)

Sharing a password vault or a file folder with another registered user is fully
zero-knowledge:

- Each shared vault/folder has its own **VK_vault / VK_folder**. On invite, that
  key is **hybrid-wrapped** (above) to the recipient's published identity and
  stored as `wrapped_vault_key` ciphertext. The server never sees it in the clear.
- **Identity verification.** The client computes
  `BLAKE2b-128(X25519_public || ML-KEM-768_public)` over the concatenated
  raw public keys and displays the result in hexadecimal. Compare it with
  the recipient over an independent channel before trusting a new identity.
  A stored fingerprint detects later changes to either key. Trust on first
  use alone cannot detect substitution during the initial exchange.
- **Accept** unwraps the vault key with the invitee's own hybrid identity —
  success proves the key was sealed to the real recipient.
- **Rotate-on-removal.** Removing a member triggers a full **re-key** (fresh
  VK_vault, manifest re-sealed, all remaining members re-wrapped) in one atomic
  server transaction. This is real cryptographic revocation of *future* access —
  not just an ACL flip. (Inherent caveat: a removed member who cached the old
  plaintext keeps that snapshot; they get no new bytes.)
- **Authorization** is fail-closed: `SharedVaultPolicy` has no owner/admin bypass,
  role checks require an active membership, and every denial is a **404** (hides
  existence). Shared-folder blobs count against the *folder owner's* quota, with
  the owner id stamped server-side (never the uploader).

## Public share links

A public link has a server-visible token and a random 32-byte secret in
the URL fragment (`#…`). Browsers omit the fragment from HTTP requests.
The receiving page can read it. Anyone with the complete link can open
an unprotected share, so keep it out of logs, chat previews and screenshots.

For password protection the browser derives a key from the fragment and
password using Argon2id with three passes and 64 MiB of memory. The first
16 bytes of the decoded fragment provide the salt. The `argon2id-v1:`
prefix identifies protected manifests. The server receives the sealed
manifest and allowed blob references. The client checks the password by
opening the manifest. A holder of the link and ciphertext can guess passwords
offline. Choose a strong password and send it separately.

Expiry and revocation restrict future server access. Recipients can retain
copies of anything they opened, even when the download button is hidden.

## Passkeys / WebAuthn

The browser extension is a full **WebAuthn authenticator**. Passkeys (standalone
`passkey` items or embedded in `login` items) are ES256 (P-256) credentials whose
private JWK is **sealed in the vault** and only ever exists transiently in the
extension's background service worker during a create/get — never on disk, never
logged, never sent to the server. Origin binding is set from the trusted
content-script context (`rpIdAllowed`, dot-boundary + bare-TLD rejection);
`none`-attestation with a zero AAGUID (no fingerprinting); user-verification =
vault-unlock.

## Browser extension

Download **ledgerline-extension-vX.Y.Z.zip** for the exact server version from
[Releases](https://github.com/MalteKiefer/Ledgerline/releases), along with its
`.zip.asc` signature. Obtain the maintainer's OpenPGP key from a trusted source
and check its primary fingerprint
`336E CBAC 4D91 0106 B8EF A52A FC35 51CF 9509 CF4A`. With that key available,
verify the archive before extraction:

```sh
gpg --verify ledgerline-extension-vX.Y.Z.zip.asc ledgerline-extension-vX.Y.Z.zip
```

Confirm that the signature is valid and made by the expected key. Extract the ZIP.
In Chromium open chrome://extensions, enable Developer mode, select Load
unpacked and choose the directory containing manifest.json.

When updating, download and verify the archive matching the new server release,
replace the unpacked files and select Reload on the extension card. Pair again
if the extension reports that its device session has expired.

Maintainers build on the signed release tag. The Actions run stages a ZIP for
review and signing. Sign the exact ZIP locally, verify it, and attach the ZIP and
its detached signature to the same draft release before publishing. A workflow
rerun produces an Actions artifact and cannot replace published files.

Manifest V3, all code shipped in-package (no remote code, strict extension CSP,
no `eval`). It **reuses the exact same crypto** as the web client (shared
canonical JSON, suite envelope, Padmé, and the hybrid-KEM unwrap) — not a second
implementation — and is gated by the same conformance fixtures.

- The extension wraps the device token and session vault key with a
  non-extractable device key. The encrypted session key expires on lock or
  browser restart. Previously paired installations must pair again.
  The encrypted offline password cache is scoped separately.
  Use HTTPS for pairing. Plain HTTP is restricted to loopback.
- Server/data access is exclusively via `/api/v1` (Sanctum device token). Broad
  host permissions exist only for autofill DOM access on login pages, not for data.
- Shared vaults are **read-only** in the extension (it unwraps with the hybrid
  seed but never wraps). Content scripts hold no secrets; the page is treated as
  hostile; messages are origin/sender-validated.

## Authentication & device tokens

- **Sign-in** is first-party (Laravel Fortify): e-mail + password (Argon2id,
  12-char minimum) with optional **TOTP 2FA** + recovery codes. Login is throttled
  per e-mail+IP, the session id is regenerated on login, and the "public computer"
  option ends the session on browser close. The `users.role` admin flag (a
  non-fillable privilege boundary) drives the workspace-admin gate — fail-closed,
  no owner/admin bypass on vault policies. Self-registration is off by default.
- **Vault unlock** is separate from sign-in (Proton-style): signing in never
  yields the vault keys — the idle lock applies even on trusted devices. Login and the ZK vault are
  independent secrets.
- **Mobile / CLI / extension pairing.** A signed-in owner authorises a new device
  by approving a QR (app) or a short-lived code (CLI/extension); the device
  collects a one-time Sanctum bearer. Tokens are **capped per user, expire,
  idle-expire, carry per-device abilities, and can be remotely wiped** (enforced,
  not advisory — after a self-erase grace the token is hard-revoked).

### Lost device and credential rotation

1. On a trusted browser open `/profile/sessions` and confirm emergency sign out
   with the account password. This rotates the remember token, invalidates the
   other web sessions and revokes all paired API tokens and outstanding
   approvals for the account. Pair trusted clients again. JSON requests from
   expired sessions receive HTTP 401. Reloading requires the new session.
2. Unlock the vault again on the trusted browser. In `/profile/encryption`,
   change the passphrase or use the recovery flow. Store the replacement
   recovery code offline. Test the new passphrase from a separate browser.
   Change the account password independently if it might have been disclosed.
3. Review public links, sharing access and security events. Rotate affected
   shared vaults and any credentials stored in an exposed vault. Treat
   retained backups and offline copies as separate recovery points.

An active client checks access on return, reconnection and periodically during
activity. A disconnected device cannot receive a revocation. Signing out cannot
erase previously copied files. Personal passphrase and recovery rotation replace
the wrappers around the same vault key. A copied vault key can still open old
ciphertext. This flow does not replace that key or reencrypt every object.

## Audit logging

Security-relevant events are recorded in a **tamper-evident** audit log
(hash-chained entries): authentication success/failure, authorization denial,
device pairing/revocation/wipe, account export/deletion, settings changes, and —
crucially — **all sharing and key events**: vault create/delete, member
invite/remove/accept/role-change, **rotate (revocation)**, identity key publish,
public-share create, and the destructive `store:reset-v3` clean-slate command.
The log records ids/roles/counts only — **never** tokens, ciphertext bodies, keys,
or any decrypted value.

## Laravel Cloud

Use an isolated environment with synthetic data for the first deployment.
Keep separate keys, databases, cache instances and buckets for each environment.

1. Select PHP 8.5, Node 26 and PostgreSQL 18. The tested Cloud image included
   Imagick, GD and Sodium without extra build add-ons. Build with
   `composer install --no-dev --no-interaction --optimize-autoloader`,
   `npm ci --include=dev` and `npm run build`. Run the existing schema setup
   with `php artisan migrate --force` during deployment. Keep the application
   key stable across deployments. Never embed production secrets in build artifacts.
2. Attach a [private bucket](https://laravel.com/cloud/docs/resources/object-storage)
   as the unscoped disk `files`. Set `FILES_DISK=files`. Do not enable a public
   URL. Check actual bucket permissions independently. The app rejects a local,
   scoped or visibly public disk on Cloud. Uploaded files and gallery originals
   above 8 MiB after encryption and padding use multipart transfer on S3.
   Allow at least 8 MiB per file plus form overhead at every HTTP layer.
   Check larger single request limits for other endpoints separately.
3. Set `APP_ENV=production`, `APP_DEBUG=false`, an HTTPS `APP_URL`,
   `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true` and a random `APP_KEY`.
   Confirm HTTPS and client IP detection behind the provider proxy.
   Keep `SECURITY_BLOCK_PRIVATE_HOSTS=true` for internet-facing integration
   targets. To connect a private service intentionally, review network egress
   and access controls before setting an explicit override.
   Use `SESSION_DRIVER=database` or attach private Valkey with `SESSION_DRIVER=redis` and
   `REDIS_CLIENT=predis`. Use `QUEUE_CONNECTION=database`, `CACHE_STORE=database`,
   `DB_QUEUE_RETRY_AFTER=3900` and `BACKUP_QUEUE=backups`. This keeps job
   reservations and scheduler locks in PostgreSQL. With a Valkey lock, a long
   backup can outlive an idle TLS connection and fail during lock release
   even when all ten artifacts are valid.
4. Enable [scheduled tasks](https://laravel.com/cloud/docs/scheduled-tasks)
   every minute and keep workers running. Use a worker for the default queue
   and a dedicated worker equivalent to
   `php artisan queue:work database --queue=backups --timeout=3600 --tries=1`.
   Reserve more than 2 GiB per backup worker. Key derivation alone can use 1 GiB
   outside PHP's memory limit. Benchmark a full batch and verification within
   the one hour job timeout. Avoid deployments during these jobs.
5. Configure a separate private S3 backup destination with independent credentials,
   a strong external `BACKUP_PASSPHRASE` and an encrypted `all` archive job.
   A passphrase alone does not enable encryption. Store recovery material offline.
   Enable storage lifecycle cleanup of abandoned multipart uploads on both
   buckets where supported. The daily `blobs:sweep-multipart` command also
   aborts upload sessions older than 24 hours within the application's blob
   prefixes. Its files disk credentials need `s3:ListBucketMultipartUploads`
   on the bucket and `s3:AbortMultipartUpload` limited to those object prefixes.
   The command never deletes completed objects. Review scheduler failures if
   the provider restricts those permissions.
   S3 and B2 stream archives in parts of `BACKUP_PART_MIB` (default 32, range
   5 to 256, maximum 10,000 parts per object). Object lists still consume memory.
   SFTP and WebDAV adapters may buffer internally.
6. Run `php artisan cloud:check` and then `php artisan cloud:check --probe`
   in the runtime. The probe checks PostgreSQL client compatibility, acquires
   a cache lock, reads queue sizes and writes, reads and deletes a random 64 KiB
   object. Check worker execution and scheduled tasks separately. Upload a file
   and a photo larger than 8 MiB, restart the runtime and verify both downloads.
   Run the [restore drill](#restore-drill) against an isolated target before launch.

Cloud access logs can retain IP addresses, paths, timing and response sizes.
Disable external request recording and inspect platform logs using synthetic data.
Ledgerline suppresses the extra Cloud exception reporter. Invitations and password
reset links use URL fragments and require JavaScript. Reissue links created before
this change. The privacy restrictions in the module descriptions also apply on Cloud.

### Runtime monitoring

Run `php artisan cloud:monitor` after two scheduler cycles. The Cloud scheduler
dispatches timestamp probes to the configured default and backup queues. A
missing signal or one older than three minutes returns a failure. A busy single
worker can also cause this alarm. Check queue depth before restarting it.
For external monitoring, scrape the bearer protected `/metrics` endpoint when
`OPS_METRICS_TOKEN` is configured. Alert on missing samples and on any
`ledgerline_heartbeat_ok` value of zero. The scheduler cannot report its own outage.

Production log handlers discard unstructured messages and request data.
Exception fingerprints allow grouping without collecting request bodies.
Use a real mail transport for delivery. Local diagnostics can contain message
contents. Security audit records and hosting provider logs have separate
retention and access controls.

### Local deployment checks

The build stages models, PDF tools and OCR data under `public/`. It verifies
CLIP downloads from Hugging Face and license files from GitHub by SHA256.
Deploy `public/clip`, `public/face-models`, `public/tesseract` and `public/build`
together. No inference service is required. Run `npm run stage:models` before
using the development server on a fresh checkout.

Run `npm run build` with Vite stopped, then `npm run test:ocr`, `npm run test:clip`
and `npm run test:browser` with Chrome
installed. The test starts an isolated app and creates a temporary SQLite database.
For S3 tests, start a disposable local emulator with private buckets `ll-browser`
and `ll-uploads`, region `us-east-1` and test credentials `testing` for both fields.
Set `LEDGERLINE_TEST_S3_ENDPOINT` to its loopback HTTP URL for the browser test and
`vendor/bin/phpunit --filter GalleryMultipartTest`. Dispose of the buckets afterward.

Run `bash scripts/test-postgres-restore.sh` with Docker, PostgreSQL 18 clients,
Node and PHP with pdo_pgsql and pdo_sqlite. This restores ten encrypted artifacts into isolated
storage and checks each blob ledger and every registered module using both
recovery methods. A separate native PHP Sodium check uses only synthetic
test keys to verify Argon2id, both wrappers, module authentication, tamper
rejection and content digests. No production service receives these keys.
This interoperability check does not constitute an independent cryptographic
audit. Before production, have an independent reviewer assess key handling,
the browser delivery chain, sharing and revocation, offline replay, recovery
and metadata exposure against the exact release commit.

### Scale and recovery checks

Run the following checks after the local build. The transfer test needs at
least 3 GiB of temporary disk space. These checks use synthetic data.

```sh
LEDGERLINE_SCALE=1 npm run test:browser
LEDGERLINE_SCALE=1 node_modules/.bin/vitest run large-transfer
LEDGERLINE_SCALE=1 bash scripts/test-postgres-restore.sh
node node_modules/playwright-core/cli.js install firefox webkit
LEDGERLINE_BROWSER=firefox npm run test:browser
LEDGERLINE_BROWSER=webkit npm run test:browser
```

The Chrome check pages and searches 50,000 document records and scrolls
through 100,000 photo records with a bounded DOM. It measures rendering
of metadata already in memory. The transfer check streams over 2 GiB
through real encryption and decryption using a disk backed test transport.
The restore drill adds 1,001 objects including 256 MiB of random payloads.
These checks do not measure cloud throughput or physical terabyte storage.

An unlocked gallery uses up to two reusable web workers for image hashing,
EXIF parsing and preview encoding. Unsupported image surfaces use a local
fallback. Locking or leaving the gallery stops the preview workers. Already
uploaded originals with incomplete previews can resume after reopening
the gallery. A closed browser cannot run this pipeline on Laravel Cloud.
Only encrypted immutable blobs are eligible for private HTTP caching.

Multipart uploads retry transient failures while the browser retains the
source file. After closing the tab, select the source again. The protocol
caps transfers at 10,000 parts of at most 8 MiB each, including encryption
and padding. Quotas may be lower. Streaming downloads to a selected file
require browser support for showSaveFilePicker. Automatic document indexing
is limited to 64 MiB per file.

With IndexedDB available, supported stores keep encrypted snapshots and
journal autosaves during connection loss. Unlocking the store again can
replay pending changes. Wait for synchronization before clearing browser
storage. Offline sign in, full page navigation, transactional writes and
original file access still require a connection.

## Backups

An `all` job writes a database dump and nine blob sources. The sources are
`files`, `gallery`, `notes`, `passwords`, `invoices`, `mail`, `contacts`,
`explore` and `shared-folders`. Each source has its own directory under
`<job-slug>-<id>/sources/<source>/`. The ten run records share a batch ID.
Jobs for a single source keep their original destination layout.

Run the database migrations before restarting workers. The first mirror run
after this upgrade performs a full reconciliation. Allow space for a new copy
of each source. Old flat backups from an `all` job stay in place and may be
incomplete. Keep them until a new backup has passed a restore drill.

- **Mirror mode** copies ciphertext and keeps a separate cursor for each source.
  Full reconciliation runs every `BACKUP_RECONCILE_HOURS`. A mirror represents
  the current files. A historical dump may reference blobs that have since been
  deleted. Use archive mode for independent historical copies.
- **Archive mode** creates a compressed tar file per blob source. Retention
  for an all-source job keeps complete verified generations together. The database always uses a full dump.
  Enable archive encryption to protect account data and wrapped vault keys.
  Store the backup passphrase, application key and vault recovery material
  separately from the destination.
- **Verification** with `php artisan backups:verify` checks the latest batch,
  including decryption of encrypted archives. Freshness is checked per enabled
  job using `OPS_BACKUP_STALE_HOURS`. Set this above the longest job interval.
  Use `php artisan backups:verify --require-full` for release checks. It fails
  without an enabled job with a complete encrypted archive batch. A passing
  verification still requires a separate restore drill. Mirror size checks alone cannot
  prove that every individual object is intact.

### Restore drill

1. Pause writes for a consistent recovery point. Select a successful batch
   with all ten sources. Use an isolated database and an empty storage disk.
   Keep the scheduler, workers and outbound integrations disabled.
2. Decrypt each encrypted archive with
   `php artisan backups:decrypt <input.enc> <output>`. Restore the decompressed
   SQL dump into the empty database or open the decompressed SQLite image.
3. For each mirror, copy the contents of the source directory to the disk root,
   preserving the inner prefix. For example, `sources/files/files/<uuid>`
   becomes `files/<uuid>`. For archives, inspect and unpack the corresponding
   tar files into the disk root. Ignore empty source markers.
4. Compare all nine restored ledgers with their objects. Check byte counts and
   hashes against the original data. Unlock a test vault from a fresh client
   with the passphrase and again with the recovery code. Verify that documents
   and media can be decrypted before allowing writes.

### Synthetic load on Laravel Cloud

Run the drill from the application root of an authorized temporary Cloud
environment with PostgreSQL 18 or newer, `psql`, `pg_dump`, Sodium, SQLite PDO,
and two distinct private S3 disks. The PostgreSQL role needs CREATE DATABASE.
Allow at least 2 GiB of runtime memory for the backup key derivation and
temporary disk space for streamed archives. Use the existing environment's
compute and buckets only if they were explicitly designated for this test.

The drill uses two new PostgreSQL databases and a random, exclusively locked
namespace within the designated buckets. It never restores into the connected
application database or inspects its application tables. It creates two
encrypted archive generations using the scheduler dispatch command and a
database-backed queue worker. A bounded sequence of background database writes
exercises the first backup's snapshot boundary. The drill restores that first
generation after verifying both batches.
Each restored object is read back from S3 and compared with the source
inventory. The final JSON records the synthetic workload, archive durations,
RTO and RPO observations, native Sodium unlock results and cleanup status.

Start with a 256 MiB smoke run and use a new run ID for the 1 GiB exercise.
Check available credit, the remaining test window and peak runtime memory
before increasing the workload. Use an outer timeout and retain the run ID for
cleanup if the process is interrupted. Set trial thresholds separately from
approved production objectives.

```sh
drill_id=$(php -r 'echo bin2hex(random_bytes(8));')
LEDGERLINE_RESTORE_DRILL_ENABLED=1 timeout --kill-after=20s 30m \
  php scripts/cloud-restore-drill.php --confirm=isolated-synthetic \
  --run-id="$drill_id" --archive-disk=archives --objects=1000 --mib=256 \
  --rto-seconds=1800 --rpo-seconds=86400
```

If the runner was stopped before it could complete cleanup, wait for the
process to exit and use the exact same run ID and archive disk:

```sh
LEDGERLINE_RESTORE_DRILL_ENABLED=1 php scripts/cloud-restore-drill.php \
  --confirm=isolated-synthetic --run-id="$drill_id" --archive-disk=archives --cleanup
```

Use the released client checks in the local restore and browser suites to
complement the native synthetic Cloud unlock tests. Review the exact release
candidate and the configured production topology separately. See
[Security and release checks](SECURITY.md#recovery).

## Deletion & crypto-shred

Deleting live records and their keys cannot erase prior database dumps,
historical archives, downloaded documents or copies held by recipients.
Include backup retention, device copies and previous integrations in any
erasure procedure.

## Transport, headers, SSRF

- **TLS 1.3 + HSTS** (preload) via Caddy on the host; plain HTTP only redirects.
- **Strict CSP** (no `unsafe-inline` scripts; a single hashed theme-bootstrap),
  `frame-ancestors 'none'`, `X-Content-Type-Options: nosniff`, COOP `same-origin`,
  tight `Permissions-Policy`, `security.txt`. Untrusted blobs served under
  `default-src 'none'; sandbox`.
- **Outbound connections** include configured storage, backup destinations
  and account notifications. Restrict network access and protect service
  credentials. The server can read configuration needed to run these jobs.
- **Rate limits** cover authentication, device pairing, recipient lookup,
  store writes and blob transfers. They cannot limit offline guessing.

## Residual metadata leakage (honest)

- Account names, email addresses, roles, device records, public keys,
  sharing relationships, permissions and token lifetimes support access control.
- The server can observe request IP addresses, timing, module names, object
  identifiers, version changes, ciphertext sizes, quotas and access patterns.
  Padding and coarse timestamps only reduce some of these signals.
- Opt-in server reminders expose delivery times. Mail archive records reveal
  message counts, sizes, timestamps, folder and trash state. Deduplication tags reveal repeat imports.
- Logs, infrastructure and backups can retain metadata beyond a session.
  A notification or storage provider can also observe requests to its service.

## Supply chain & static analysis

- Lockfiles and Docker image digests pin builds. Both the Composer audit
  and the npm audit for runtime dependencies are blocking CI steps.
- **PHPStan level 10 (max)** + Pint + Vitest + ESLint + the full test suite gate
  every change; **Rector** dry-run report; **gitleaks** secret scan over the full
  git history (blocking) + a local `pre-push` hook; **Trivy** fs scan; **SBOMs**
  in both SPDX and CycloneDX. The branch rules prevent merging a pull request
  with a failed required check on `main` or `develop`. Production release
  approval is recorded separately in [security and release checks](SECURITY.md).

---

## API

The mobile app / CLI / extension authenticate via a **QR device pairing exchange**:
scan the pairing QR from the web profile page (`POST /api/v1/auth/pair`), poll for
owner approval (`POST /api/v1/auth/pair/collect`), and receive a Sanctum bearer
token sent as `Authorization: Bearer <token>` on every subsequent request. All
endpoints are under `/api/v1`.

Use `GET` and `PUT` on `/store/{module}`, `/files/store` and `/gallery/store`
for sealed stores. Encrypt content locally before sending it. Retired
endpoints can return HTTP 410. Never retry by sending plaintext elsewhere.

The device API requires the current account password in request bodies for
two-factor management, personal vault rotation, account deletion and admin user
mutations. Enrollment QR and recovery code reads use POST for that reason.
Shared vault invitation requests include the manifest version of the key they
wrap. A conflict requires reloading the current key and member list.

See [the OpenAPI 3.1 reference](openapi.yaml) for supported operations.

---

## Development workflow

- **Git Flow.** `develop` is the working branch; every `main` commit is a tagged
  `vX.Y.Z` release (app + extension carry the same version). Merge with `--no-ff`.
- **Gates (all green before a release):** Pint, PHPStan level 10, ESLint, Vitest,
  the full PHP test suite, EN/DE/RU language parity, a zero-knowledge scan (no new
  plaintext columns / server render paths), `openapi.yaml` in sync, and `CLAUDE.md`
  + the security register updated in the same commit.
- **Tests:** `php artisan test --teamcity`. Run `PhotoEditTest` in a filtered chunk
  — it can segfault under imagick/GD and mask later tests.
- **Conventions:** monochrome icons via `<x-icon>` only; EN/DE/RU parity for every
  string; no AI references in code, comments, commits or releases; assets bundled
  locally (no CDNs/telemetry); only `README.md` + `CLAUDE.md` are Markdown.

---

## License

Ledgerline is released under the [MIT License](LICENSE). Third party components retain their respective licenses.
