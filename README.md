# life-dashboard

Self-hosted dashboard for one person's life. PHP renders the pages, vanilla JavaScript and plain CSS run in the browser, PostgreSQL stores the data, and `services/` is the Python package for MCP, sync, and realtime push. Claude, Grok, and other MCP clients read and write through scoped tokens.

Evolved from [`personal-dashboard`](https://github.com/davidmcferrin-spec/personal-dashboard) (Dreamhost, SQLite). The home server stack is Ubuntu 26.04 LTS, Apache, PHP 8.5, PostgreSQL 18, and Python.

Phases L0–L7 are in the tree. See [Roadmap](#roadmap).

![Home briefing in the dark glass layout](docs/screenshots/home.webp)

## Screenshots

These frames use a fictional demo account. Nothing in them is from a live server. Regenerate with `php scripts/seed-demo.php` and `node scripts/capture-screenshots.mjs` (Playwright, installed for the capture only, and `cwebp`). Desktop shots are 1440×900. Phone shots are 390×844.

<table>
<tr>
<td width="32%"><img src="docs/screenshots/home.webp" alt="Home briefing"><br>Home briefing</td>
<td width="32%"><img src="docs/screenshots/palette.webp" alt="Ctrl+K palette"><br>Ctrl+K palette</td>
<td width="32%"><img src="docs/screenshots/settings.webp" alt="Settings hub"><br>Settings hub</td>
</tr>
<tr>
<td><img src="docs/screenshots/todos-settings.webp" alt="Todos settings drawer"><br>Todos with its settings drawer</td>
<td><img src="docs/screenshots/health.webp" alt="Health"><br>Health, with range status</td>
<td><img src="docs/screenshots/money.webp" alt="Money"><br>Money</td>
</tr>
<tr>
<td><img src="docs/screenshots/shopping.webp" alt="Shopping"><br>Shopping</td>
<td><img src="docs/screenshots/clock.webp" alt="Clock and timers"><br>Clock and timers</td>
<td><img src="docs/screenshots/trips.webp" alt="Travel board"><br>Travel board</td>
</tr>
<tr>
<td><img src="docs/screenshots/vault.webp" alt="Vault"><br>Vault</td>
<td><img src="docs/screenshots/audit.webp" alt="Audit"><br>Audit</td>
<td><img src="docs/screenshots/alerts.webp" alt="Alerts"><br>Alerts</td>
</tr>
<tr>
<td><img src="docs/screenshots/home-light.webp" alt="Home in the light theme"><br>Home, light theme</td>
<td><img src="docs/screenshots/home-phone.webp" alt="Home on a phone"><br>Home, phone width</td>
<td><img src="docs/screenshots/health-phone.webp" alt="Health on a phone"><br>Health, phone width</td>
</tr>
</table>

## Features

### Glass shell

Every signed-in page uses the glass layout. The sidebar is Home, Pinned (Todos, Money, Vault), Spaces, and Settings. Tabs join pages that belong together. The appearance menu picks light, dark, or system, and one of seven background colors: Deep blue, Original, Aurora, Ocean, Forest, Ember, and Graphite. The default is dark with Deep blue.

`Ctrl+K` opens the bar at the top. Type to find a page or a note, ask a question, or add a todo. A plain lookup such as net worth, bills due, or the packing list is answered from stored data, under the same scopes as its page. Another question gives the model only the facts it is about. Those facts go to Ollama and are not sent to Grok or an OpenAI-compatible URL.

The slider button beside the page name opens that tool's settings drawer. The rest of the settings live on `/settings`, grouped as You and this app, AI and access, Finance, Health, Servers and home, and Travel and weather.

### Home

Home is the briefing: what needs you, what is coming up, the assistant's take, habits, quick log, money, shopping, and servers. Widgets sit below the briefing. Home reads itself again every 30 seconds and a moment after something changes, and swaps only the panels whose markup changed. Widgets refresh every minute, or sooner over the realtime socket.

The Privacy button (`Alt+P`) takes the kinds picked under Settings → Appearance and home off the page. Needs you, Coming up, and the assistant's take stay and lose only the rows and sentences about a hidden kind. Each browser remembers whether privacy is on. It hides the screen. It is not an access control.

### Stores

Health readings live in `health_samples`, `health_points`, `health_daily`, and `health_workouts`. Briefs live in `digests`, with `kind` `agent`, `grok`, `morning`, or `health`. Settings live in `settings_registry`. A sinking fund is a `money_envelopes` row with `job_type` `sinking`. Water is the `water_ml` tracker.

### Health

`/health` shows today's readings with a cited range status: green, yellow, or red, plus stale and neutral. Units, water unit, serving sizes, and goals are on Settings → Health.

A value logged by hand outranks a device sample for that day on meal, body, hydration, protein, blood pressure, steps, sleep, HRV, and resting heart rate. Among devices, Samsung Health and Health Connect outrank later clouds.

Water is always stored in millilitres. AG1 is logged once a day. AG1 and the first two coffees of a local day count as water, at the serving sizes on Settings → Health. The Bathroom page (`/health/bathroom`) keeps the pee log and the bowel log. The bowel log records a Bristol type from 1 to 7, and a gap is 3 whole days with nothing logged. The Food log (`/health/meals`) keeps meals with their time and nutrition.

The Android app in `android/health-bridge/` posts Health Connect samples, logs water, AG1, coffee, bowel movements, pee, and meals, rings timers, shows dashboard notifications, and offers a newer build from GitHub Releases. See [Phone app and Strava](#phone-app-and-strava).

### Money, shopping, and kitchen

Money has accounts, transactions, budget, debt snowball, recurring bills, envelopes, payday, sinking funds, Baby Step, food week, bills due, retirement, and credit score. Bank balances use Plaid. Keys are entered on Money. A one-time CSV import is in `docs/money-import.md`.

`/shopping` groups what to buy by aisle. `/pantry` holds lots, products, recipes, and meal prep. Adding lots takes up to 200 items in one call. A grocery order, including a Walmart order pasted as text, CSV, or JSON, is imported once by store and order number, and substitutions are kept. Weekly limits for Groceries and Eating out live in `money.options`.

### Clock, timers, alerts

`/clock` has a full-screen clock and timers that count down, count up, or run until a time of day. The server owns the finish time. The nearest timer shows in the top bar. Dismissing one on any device silences it on the rest.

`/alerts` watches a reading and sends a notification: a Wake Hub temperature, wattage, battery, or on and off, an uptime check, this server's own readings, or a Home Assistant sensor, switch, lock, cover, or person (an admin's rules only). Rules are checked every 5 minutes. Under Where each one goes, Web, Pod, and the phone are set per source. Quiet hours on the pod hold a message unless it is set to pop up. Everything that tells the person something is a `notifications` row. The phone reads `/api/v1/notifications?phone=1`. There is no push service of our own.

**Faster urgent alerts:** an alert set to pop up on the phone can also go out at once through your own ntfy server. It is off until an admin sets it on the Alerts page, and can leave out what the alert says. The phone app then shows the same alert without a sound.

**Backup and job alerts:** the same 5 minute check reads the nightly backup's result and every scheduled job. A backup that failed, is over 36 hours old, or has no copy off the server, and a job that fails or stops running, tells each admin once, and once more when it works again. Settings → System shows the backup beside the jobs. If the alert job itself or the whole server stops, nothing here can say so.

### House and automations

`/house` shows Home Assistant's devices by room, for an admin. A row has the one action that fits now, and Details has every other action, a camera's picture, the last 24 hours, and everything the device reports. Unlocking, opening, switches, scenes, and scripts ask first. The same is at `/api/v1/homeassistant` and in the `ha_` MCP tools, and it is all of Home Assistant's API: each REST call has its own tool, `ha_request` reaches any other REST address, and `ha_command` sends any WebSocket command and can listen for up to 20 seconds. Lists are read as compact template JSON, and one entity is read by id. Every service can be called; the ones that matter ask first. Settings hold the URL, the encrypted token, the timeout, and which entities the House page shows, which does not limit automations or assistants. A key needs `homeassistant:read` or `homeassistant:write`, which only an admin can grant on Settings → AI connections. Not covered: a live video stream, a file upload, and an answer over 8 MB.

`/automations` is for anything the dashboard can see and anything it can do. Each automation has three parts:

- **When any of these happens:** you or the car arrives or leaves, any Home Assistant entity or attribute changes or passes a number, a Home Assistant area, presence, history, or the other readable House facts, a Wake Hub, uptime, server, or health reading, an alert, a time, sunrise or sunset, every so often, a calendar event, a finished timer, a Home Assistant event, or a call to the automation's own web address. Most can be asked to stay so for some minutes first.
- **Only if:** conditions in groups of all, any, or none, as deep as needed. One of them is day or night by the sun at Home, where each end can be moved up to 240 minutes, such as from 5 minutes before sunset to 5 minutes after sunrise.
- **Do:** steps in order, with if, or else if, and otherwise, wait, wait until, repeat, and stop. A step can send a notification, call any Home Assistant service, set or delete a Home Assistant state, fire an event, render a template, check config, run an intent, call a Home Assistant address, send a WebSocket command, run a Wake Hub salvo or device, control Spotify, start a timer, add a todo or something to buy, write in the vault, log water, ask the assistant, act on an Unraid container or VM, or call another address of the dashboard's own API.

A **block** is steps under one name. Change it once and it changes in every automation that uses it. A text can hold live values, such as `{trigger.value}` or `{ha|sensor.office|state}`.

Every step that does something asks first, on the dashboard and on the phone with Yes and No. No answer in time means no. Tick Just do it on a step to skip that. Sending a notification and asking the assistant never ask. The phone app looks about every 10 minutes, so a question can take that long to reach it. Turn on **Alerts at once** in the app's settings, or use an ntfy server, to get it within seconds.

Tick **Show in the phone app** on an automation to run it from the phone. The app lists only the ticked ones on its Automations page, and offers the same ones for a 1x1 widget. One whose steps all say Just do it runs at a tap. Any other shows its steps and asks first.

Try it shows which way each if goes now, and does nothing. What ran shows every step of each run. A test that cannot be answered stops the run; it never counts as otherwise. An automation that starts 30 times in 10 minutes is turned off and says so. Automations cannot reach money, files, code, settings, keys, or deploys, and hold no codes or passwords: set a lock's default code in Home Assistant.

`lifedash-automations` keeps one connection to Home Assistant open, so a sensor acts in about a second. If it stops, everything is still checked every 2 minutes. A web address runs on a POST. Opened in a browser it shows a Run it button, so a link preview never sets it off. It works from wherever the dashboard can be reached, so Cloudflare Access stops calls from outside unless `/hooks/` is let through there.

Set places such as Home on the same page. A room inside the house is too small for GPS, so use its occupancy sensor. Your position comes from the phone app about once an hour, or at once from a Home Assistant person or device tracker. The car's comes from Home Assistant.

### Calendar and documents

`/calendar` reads any number of calendars (up to 20) from their iCal address: Google, Outlook, iCloud, or another public https host. They are read every 15 minutes and never written to. Events show in Coming up on Home and in the morning brief, and each calendar can be kept off Home. The address is encrypted and never shown again. An address on the local network is refused.

`/documents` logs a passport, policy, warranty, or receipt: when it expires, where it is kept, and a link to the file. Reminders come on the day set for each one, 7 days before, and that day, from 8:00 AM. It stores no file and no document number.

### Travel

`/trips` is the travel board: the next trip, its flights, and a packing list. The list is the `# Packing` section of the trip's vault page. A trip can hold a lodging address and check-in and check-out, filled from its hotel stays when those are empty. The same confirmation number updates that trip or flight instead of adding another. Flight watches poll from 24 hours before departure. A flight shows the local time at each airport, with the stored offset, and your own time beside it when that differs. Enter times as they are on the ticket. Package tracking uses UPS, FedEx, and DHL when those keys are saved, and link-only carriers otherwise.

`/trips/map` draws the places you flew to, the hotels you stayed at, and where the phone was, by year. A stay keeps the chain, property, confirmation, nights, and whether it was paid or on points, and can belong to a trip. Loyalty nights per chain per year are on the stays loyalty read. A tracked flight is added about 12 hours after it lands, and older ones are added by hand from an airport code or city. The map and the airport list are files in this repo, so no position is sent to a map service. Where the phone was is kept 730 days by default, and can be deleted.

### Vault, todos, and the rest

The vault (`/brain`) is Markdown pages with folders, wikilinks, revisions, and search. A checkbox in a note can be ticked while reading. Each saved version shows who wrote it and when. The Brain (`/brain/graph`) draws the vault as a 3D brain: a folder is a nebula, a page is a star, and a page and its links light up when you or an AI read it (blue) or change it (amber). Drag to turn, scroll to fly in, and click a page to read its start. Follow AI flies to each page an AI touches, and Replay today plays the day again. Todos live at `/todos`, with a board that can filter or group by project. Project hubs at `/projects` point at GitHub repos, vault pages, Dropbox paths, links, and snippets.

Also shipped: habits and mood, metrics widgets, news and Reddit, Spotify, weather, bookmarks, clipboards and CloudPad, files, calls, investing, stocks (including a read-only Google Sheet), fitness coaching, handoffs, the morning brief, ping targets, Wake Hub, and the Agents page for OpenCode, Claude Code, Grok CLI, Ollama, and Hermes.

### Homelab

`/homelab` reaches Unraid, qBittorrent, Sonarr, Radarr, Jellyfin, Plex, and Prowlarr by the URL saved on Settings → Homelab. Secrets stay encrypted and masked. Scopes are per service. `read`, `write`, and `*` do not grant them.

Ollama, Hermes, and OpenCode run on the same machine and are reached through the Life-Dashboard MCP (`ollama_*`, `hermes_*`, `opencode_*`). Settings → Local AI, Assist, and Agents hold their addresses and keys.

### MCP

`lifedash-mcp` registers 763 tools and keeps 25 old names as aliases, 788 names in all. `tools/list` with no cursor returns every registered tool. A call still needs a valid key, that key's scopes, and the user id on the key. Settings → AI connections sets scopes and revokes keys. See [MCP](#mcp).

### Other features

- **Auth** — session login and auto-login tokens (`/auto/{64-char token}`). The database stores SHA-256 of the token.
- **Audit** — Settings → Audit shows tool use per day, key, and tool, and the latest actions. MCP tools `tool_usage` and `get_audit_log` read the same log.
- **Wake Hub** — Wake-on-LAN, AMT, PDUs, plugs, JetKVM, UPS, Roku, Samsung, and Android TV. Temperature limits for a Pill probe are set in Wake Hub. The dashboard passes those alerts on.
- **Search** — Google, DuckDuckGo, Bing, Grok, or Claude, per user.
- **Multi-user** — per-user preferences, feed toggles, and bookmarks.

## Stack

| Layer | Technology |
|---|---|
| OS | Ubuntu Server 26.04 LTS (Minisforum AI X1 Pro 470) |
| Web | Apache 2.4 (event MPM) → PHP-FPM 8.5 over a Unix socket |
| Database | PostgreSQL 18 (Unix-socket peer auth, huge pages), pgvector from Phase L4 |
| App | Server-rendered PHP + vanilla JS, Tailwind CSS (pre-built) |
| Services | Python 3 (`services/` — MCP server, sync workers, realtime push from Phase L1+) |
| Scheduling | systemd timers (`deploy/systemd/`) — replaces the Dreamhost crontab |
| Secrets | `systemd-creds` (TPM2-bound) → decrypted to tmpfs at boot |
| Access | LAN HTTPS (`dash.<domain>`, Let's Encrypt via Cloudflare DNS) + UniFi Teleport remotely · Cloudflare Tunnel (`dash.<domain>` for the app, `mcp.<domain>` for MCP) |
| Backups | `pg_dump` nightly, and a restic copy to Dropbox or S3 set on Settings → Backups |

## Project Structure

```
/
├── bootstrap.php           # App bootstrap (config, autoload, helpers)
├── composer.json
├── .env.example            # Config template — copy to .env
├── public/                 # Web root — point Apache here
│   ├── index.php           # Front controller
│   ├── .htaccess           # URL rewriting + security
│   └── assets/
│       ├── css/
│       │   ├── tailwind.css   # built — run npm run build:css after template/class changes
│       │   ├── glass.css      # tokens, shell, shared g-* parts
│       │   ├── glass-pages.css
│       │   ├── lifedash.css   # shared widget grid (plain CSS, no build)
│       │   └── vault.css      # vault editor; other features are sibling sheets
│       ├── vendor/gridstack-12.6.0/  # vendored GridStack (MIT)
│       └── js/
│           ├── lifedash-api.js        # /api/v1 client + formatters
│           ├── lifedash-grid.js       # grid, edit mode, add/configure/history
│           ├── lifedash-renderers.js  # native widget renderers (SVG charts)
│           ├── lifedash-realtime.js   # WebSocket + polling fallback
│           ├── lifedash-trackers.js   # /settings/trackers
│           ├── dashboard.js
│           ├── clipboards.js
│           ├── clipboard-widget.js
│           ├── widgets.js
│           ├── flights-manage.js
│           └── packages-manage.js
├── src/
│   ├── Config.php
│   ├── Auth/Auth.php
│   ├── Api/                  # JSON handlers (Api/V1 = /api/v1 platform API)
│   ├── Tracking/             # metrics, datapoints, habits (L1)
│   ├── Widgets/              # widget type registry, grid, widget data (L1)
│   ├── Bookmark/
│   ├── Settings/
│   ├── Clipboard/
│   ├── Flight/               # OpenSky + FlightAware providers
│   ├── Package/              # UPS/FedEx/DHL + link-only carriers
│   ├── Ping/
│   ├── Stock/
│   ├── Support/HttpClient.php
│   ├── DB/
│   └── Router/
├── templates/
│   ├── dashboard.php       # Home briefing
│   ├── brain.php           # Vault
│   ├── login.php
│   ├── settings.php        # Settings hub
│   └── partials/
│       ├── glass-shell-open.php
│       └── home-briefing.php
├── cron/                   # systemd jobs: feeds, flights, packages, pings, stocks, and the rest
├── resources/
│   └── css/tailwind.css      # Tailwind source (@tailwind directives)
├── package.json              # npm run build:css (dev only; commit built tailwind.css)
├── tailwind.config.js
├── scripts/
│   └── migrate.php         # DB migration + first-run setup
└── storage/                # NOT in web root
    ├── cache/
    └── logs/
```

life-dashboard additions:

```
├── database/pgsql/          # Versioned PostgreSQL migrations (NNNN_name.sql)
├── setup.sh                 # One-command install: place app, secrets, provision, DB init, verify
├── deploy/
│   ├── provision.sh         # Server configuration (called by setup.sh; idempotent)
│   ├── apache/ php/ postgresql/ systemd/
│   ├── bin/                 # lifedash-deploy, -env, -backup, -job, -tunnel-setup
├── services/                # Python package `lifedash` (config, db, log, healthcheck)
├── scripts/
│   ├── migrate-sqlite-to-pgsql.php   # One-shot import from personal-dashboard
│   └── sql-lint-pgsql.php            # PREPAREs every SQL string against PostgreSQL
└── tests/
    ├── Unit/ Integration/   # PHPUnit
    └── smoke/smoke_http.py  # End-to-end HTTP smoke test (stdlib Python)
```

## Server setup (home server)

Assumes a fresh **Ubuntu Server 26.04 LTS** install, reachable over SSH on your LAN.

### Quick start — `setup.sh`

```bash
git clone https://github.com/davidmcferrin-spec/life-dashboard.git
cd life-dashboard
sudo ./setup.sh
```

`setup.sh` does the whole install in one pass and is safe to re-run:

1. Places the app at `/srv/lifedash/app` (cloned from your checkout, so root needs no GitHub credentials)
2. Asks for the HTTPS details (dashboard hostname, Let's Encrypt email, Cloudflare DNS token) and any extra subnet to allow (your Teleport range)
3. Builds the `.env`: asks for your existing `APP_SECRET` (reuse the Dreamhost one when migrating) and time zone, then encrypts it and deletes the plaintext
4. Runs `deploy/provision.sh`: packages, PostgreSQL, Apache, PHP-FPM, HTTPS certificate, timers, backups, firewall, cloudflared
5. Installs Ollama on loopback, then Hermes Agent and OpenCode against it, and queues `lifedash-coder` when the machine can hold a 7B model
6. Keeps `APP_URL` / `SESSION_SECURE` in the encrypted `.env` matched to HTTP or HTTPS mode
7. Initialises the database: creates a new admin user, or imports personal-dashboard
8. Verifies `/healthz`, `lifedash-healthcheck`, and the Hermes gateway

Re-runs remember the HTTPS and firewall settings (`/etc/lifedash/provision.conf`), so a plain `sudo ./setup.sh` is enough later.

Useful flags:

| Flag | Effect |
|---|---|
| `--env-file FILE` | use an existing `.env` (e.g. Dreamhost's with the DB block edited) |
| `--import-sqlite FILE` `--uploads DIR` | import personal-dashboard data and uploaded files |
| `--skip-orphans` `--truncate-long` | importer tolerances (see migration section) |
| `--fresh` | new admin user, no import |
| `--yes` | non-interactive, accept defaults |
| `--dry-run` | print every action without changing anything |
| `--ui-host` `--acme-email` `--cf-token-file` | HTTPS settings (prompted if omitted) |
| `--allow-cidr CIDR` | extra firewall source range, repeatable (UniFi Teleport subnet) |
| `--skip-tls` | HTTP only for now |
| `--lan-cidr` `--with-tailscale` `--skip-firewall` `--skip-cloudflared` | passed through to `provision.sh` |

Example migration in one command:
```bash
sudo ./setup.sh --env-file ~/dreamhost.env --import-sqlite ~/dashboard.db --uploads ~/uploads
```

The steps below are what `setup.sh` automates, for reference or manual installs.

### 1. Clone to `/srv/lifedash/app`

```bash
sudo install -d /srv/lifedash
sudo git clone https://github.com/davidmcferrin-spec/life-dashboard.git /srv/lifedash/app
```

(Private repo: use a GitHub fine-grained token with read access to this repo, or a deploy key. `lifedash-deploy` pulls as root, so root needs this access for later updates.)

### 2. Prepare the `.env`

Start from `.env.example`. If you are migrating, start from your **Dreamhost `.env`** instead and change only the database block — **keep `APP_SECRET`** (it signs sessions and encrypts stored Dropbox/S3 credentials):

```ini
DB_DRIVER=pgsql
DB_PGSQL_SOCKET_DIR=/var/run/postgresql
DB_NAME=lifedash
DB_USER=lifedash
DB_PASS=
APP_URL=https://dash.<yourdomain>
AUTO_MIGRATE=false
```

### 3. Provision

```bash
sudo /srv/lifedash/app/deploy/provision.sh --env-file /home/you/lifedash.env
shred -u /home/you/lifedash.env        # the encrypted copy is all you need now
```

This installs and configures Apache, PHP-FPM, PostgreSQL (tuned, huge pages), the HTTPS certificate, the Python venv, systemd timers, nightly backups, cloudflared, UFW and fail2ban. It is safe to re-run. See `provision.sh --help` for options.

**Ubuntu 26.04 specifics handled for you**
- **php-fpm, not mod_php:** 26.04's Apache unit sets `MemoryDenyWriteExecute=yes`, which breaks PHP's JIT under mod_php.
- **Huge pages for PostgreSQL:** a Linux 7.0 change causes a large PostgreSQL slowdown unless shared memory uses huge pages. The script sizes `vm.nr_hugepages` from `postgres -C shared_memory_size_in_huge_pages` and checks `huge_pages_status`.

### 4. HTTPS on the LAN (and over Teleport)

You need a domain on **Cloudflare DNS** (a Cloudflare Registrar domain works as-is). The same domain serves the certificate and the public MCP tunnel.

1. **Cloudflare API token:** dash.cloudflare.com → My Profile → API Tokens → Create → *Edit zone DNS* template → Zone Resources: *Include → Specific zone → your domain*. `setup.sh` asks for it (input hidden) and stores it root-only in `/etc/lifedash/cloudflare.ini`.
2. **Certificate:** certbot proves ownership with a DNS TXT record (DNS-01), so the dashboard name never needs a public A record and your LAN IP stays private. Renewal is automatic (`certbot.timer`), and Apache reloads on renewal.
3. **Local DNS on the UDM:** add a record `dash.<yourdomain>` → the server's LAN IP (UniFi Network → Settings → Routing → DNS, or Policy Engine → DNS on newer UniFi OS versions). `setup.sh` prints the exact IP.
4. **Teleport:** connected devices use the UDM for DNS, so `https://dash.<yourdomain>` works on the road too. If Teleport clients get their own subnet, allow it: `sudo ./setup.sh --allow-cidr <teleport-subnet>`.

Port 80 redirects to HTTPS for everything except loopback, which cloudflared and the on-box health checks use. Without a hostname (`--skip-tls`), the UI runs HTTP-only with `SESSION_SECURE=false` until you add one.

Tailscale is optional (`--with-tailscale`) if you ever want it alongside Teleport.

### 5. Database: fresh start or import

Fresh:
```bash
sudo -u lifedash php /srv/lifedash/app/scripts/migrate.php     # prompts for the admin user
```

Migrations live in `database/pgsql/` as `NNNN_name.sql`. The latest in this tree is `0098_alert_channels.sql`. Deploy runs `scripts/migrate.php` after the pre-migration `pg_dump`.

Or import personal-dashboard — see [Migrating from personal-dashboard](#migrating-from-personal-dashboard).

### 6. Verify

```bash
curl -s http://127.0.0.1/healthz                                  # {"status":"ok"}
sudo -u lifedash /srv/lifedash/venv/bin/lifedash-healthcheck      # JSON; exit 0 ok / 1 warn / 2 fail
systemctl list-timers 'lifedash-*'
python3 /srv/lifedash/app/tests/smoke/smoke_http.py --base https://dash.<yourdomain> --user <you> --password-env PW
```

`/settings/system` (admin) shows job health and PostgreSQL version, size and pending migrations.

### Local coding agents

`setup.sh` leaves the existing Ollama on `127.0.0.1:11434` and adds Hermes Agent and OpenCode beside it. Both use the OpenAI-compatible endpoint `http://127.0.0.1:11434/v1`. The dashboard chat at `/hermes` (admin) talks to the Hermes gateway on `127.0.0.1:8642`, not to Ollama directly.

The coding model is `qwen2.5-coder:7b`, published as `lifedash-coder` with `num_ctx` 65536. Qwen2.5-Coder can call tools, and its native window is 128k, so 64k is inside the model. The default Ollama tag is about 4.7 GiB of Q4 weights, and a 64k cache adds about 4 GiB. A 12 GiB GPU holds both. An 8 GiB GPU, or 16 GiB of RAM with no GPU, is the same bar this host already uses for `qwen2.5:7b`; some layers then sit in system RAM. `gemma4:31b` and `qwen2.5-coder:32b` need about 24 GiB for the weights and closer to 40 GiB to keep a 64k dense cache on the GPU, so they are not installed by default. The pull is skipped when the hardware plan is below that 7B tier. Context is pinned on `lifedash-coder` only, so the dashboard chat and embedding models stay small.

```bash
curl -fsS http://127.0.0.1:11434/api/tags
curl -fsS http://127.0.0.1:8642/health
systemctl status lifedash-hermes-gateway
ollama show lifedash-coder
sudo hermes
opencode --version
```

`sudo hermes` drops to the `lifedash` user. `opencode` reads `/etc/lifedash/opencode/opencode.json`. The model pull is a background oneshot (`lifedash-agent-model.service`) and does not hold setup.

`lifedash-preflight` is the on-box gate before a review handoff. It checks the changed files in a detached worktree of the exact head, then, when those checks are green, runs `opencode run --agent pr-reviewer` from `/etc/lifedash/opencode-review`. That config denies every tool except `read`, `glob`, `grep`, and `list`, and it blocks `.env` files. Deploy does not copy it over `/etc/lifedash/opencode/opencode.json`. Each run writes `record.json` (`preflight.run.v1`) and `summary.md` under `/var/lib/lifedash/preflight`. One run holds the lock, at `nice -n 10`, so a CPU Ollama job does not starve the dashboard.

`opencode-serve.service` listens on `0.0.0.0:4096` with basic auth so the LAN can reach it. UFW allows that port from the same LAN CIDR as SSH and the dashboard, and refuses `0.0.0.0/0` and `::/0`. Deploy installs the unit and leaves it stopped until `/etc/lifedash/opencode-serve.env` has `OPENCODE_SERVER_PASSWORD`. When that unit is already running, a changed unit file is restarted. The port is not added to cloudflared or OpenTunnel. Ollama stays on `127.0.0.1:11434`. Details: [docs/deploy/opencode-preflight.md](docs/deploy/opencode-preflight.md).

### 7. Backups off this server

Open **Settings → Backups** and pick Dropbox (the one already connected on Settings → Clipboard) or an S3 bucket. Saving starts a backup right away, so you see whether it works. There is no file to edit and no command to run. Until a place is picked, the nightly `pg_dump` stays in `/var/backups/lifedash` only.

**Save the recovery key from that page in your password manager.** Without it the copies cannot be opened. To restore on a new server, run `restic restore latest` with that key as `RESTIC_PASSWORD` and the same place as `RESTIC_REPOSITORY`.

### 8. Cloudflare Tunnel (dashboard and MCP)

The same Cloudflare zone that issues the LAN certificate can front two public hostnames. `dash.<domain>` is the PHP app, including the realtime socket at `/ws`. `mcp.<domain>` is the MCP server. OAuth consent stays on the dashboard hostname so the existing login session is the approval step.

Create a remotely managed tunnel in Cloudflare Zero Trust and copy its token. Then, signed in as an admin:

1. **Settings → Setup → Public URLs.** Dashboard URL `https://dash.<your-domain>`. MCP URL `https://mcp.<your-domain>/mcp`. Leave MCP bind on **All interfaces** until every existing bot uses the tunnel. **Save**, then **Restart MCP service**. The bind applies after that restart.
2. **Settings → AI connections.** **Allow plain HTTP MCP access (LAN IP)** stays on so a bot that still uses `http://<lan-ip>:8765/mcp` keeps working. That checkbox is the switch. **Save**. A bearer token cannot change it.
3. **Settings → Tunnel.** Paste the tunnel token. Dashboard hostname `dash.<your-domain>`. MCP hostname `mcp.<your-domain>`. **Save**. Copy the two routes into the tunnel's public hostname routes in Zero Trust:
   - `dash.<your-domain>` → `http://localhost:80`
   - `mcp.<your-domain>` → `http://localhost:8765`

   **Start**. The page shows Connected or Not connected. **Stop** and **Restart** are on the same page. If cloudflared is already running, the page shows that status and leaves the service in place. A token is not required, and the page does not install a second tunnel.

The dashboard route origin is port 80. cloudflared reaches Apache on loopback. The LAN UI stays on HTTPS. A tunnel that already has `/etc/cloudflared/config.yml` still starts when this page has no token saved.

Turning plain HTTP off does not change the listen address and does not need a restart. The next plain HTTP JSON-RPC call gets HTTP 403 and the message names the MCP URL. A request cloudflared proxies (loopback, `X-Forwarded-Proto: https`) still works. MCP bind stays on all interfaces. Choose **Loopback only** on Settings → Setup and press **Restart MCP service** only when you also want the LAN port closed. After that, a LAN client is refused at connect time and does not see the 403. The tunnel still dials `127.0.0.1:8765`.

In Claude, add a custom connector with this URL:

```text
https://mcp.<your-domain>/mcp
```

Claude opens `https://dash.<your-domain>` for consent. Sign in if that browser is not already signed in, then allow the scopes. Static bearer tokens on Settings → AI connections are unchanged.

LAN access by IP is unchanged. A forwarded `https` scheme is trusted only when the connection comes from cloudflared on localhost. Details: [docs/deploy/cloudflare-access.md](docs/deploy/cloudflare-access.md).

## Day-to-day operations

| Task | Command |
|---|---|
| Re-run full setup | `sudo ./setup.sh` (from a checkout; idempotent) |
| Deploy latest `main` | `sudo lifedash-deploy` (pull → deps → pre-migration `pg_dump` → migrate → reload → verify). Agents queue the same update with MCP `deploy_update`, which writes a spool file: [docs/deploy/self-update.md](docs/deploy/self-update.md) |
| Integration settings | Settings → Setup (Spotify, weather, public URLs, MCP bind). Secrets show the last 4 characters, with Replace and Clear |
| Restart MCP | Settings → Setup → Restart MCP service |
| Tunnel | Settings → Tunnel (token, hostnames, Start / Stop / Restart) |
| Boot secrets | `APP_SECRET` and the database password stay in the environment `setup.sh` installs (`sudo lifedash-env edit` is only for those) |
| Run a job now | `sudo systemctl start lifedash-job@feeds` (feeds, flights, packages, pings, stocks, shares, prune, media, reddit, routines, plaid, stocksheet, host, strava, alerts, calendar, automations) |
| Job logs | `storage/logs/<job>.log` · `journalctl -u 'lifedash-job@*'` |
| Backup now / list | Settings → Backups · `sudo lifedash-backup snapshots` |
| PHP errors | `storage/logs/php-error.log` · `/var/log/apache2/lifedash_error.log` |
| CheckMK | local check `lifedash` is installed automatically if the agent is present |
| Automations | `systemctl status lifedash-automations` · `journalctl -u lifedash-automations` (checked every 2 minutes while it is down) |
| Realtime push | `systemctl status lifedash-push` · `journalctl -u lifedash-push -o cat \| jq` (UI falls back to 60 s polling while it is down) |

## Migrating from personal-dashboard

1. **Copy data off Dreamhost** (the SQLite file and uploaded files):
   ```bash
   scp dh_w9tij7@<dreamhost-host>:personal-dashboard/storage/dashboard.db /tmp/dashboard.db
   rsync -a dh_w9tij7@<dreamhost-host>:personal-dashboard/storage/uploads/ /tmp/uploads/
   ```
2. **Dry run** (read-only; checks every row for type, length and foreign-key problems):
   ```bash
   sudo -u lifedash php /srv/lifedash/app/scripts/migrate-sqlite-to-pgsql.php --sqlite=/tmp/dashboard.db --dry-run
   ```
   If it reports orphaned rows (children whose parent was deleted), add `--skip-orphans`. For over-length text, add `--truncate-long`.
3. **Import** (single transaction; ids preserved; sequences reset; row counts verified):
   ```bash
   sudo -u lifedash php /srv/lifedash/app/scripts/migrate-sqlite-to-pgsql.php --sqlite=/tmp/dashboard.db
   sudo -u lifedash php /srv/lifedash/app/scripts/migrate.php     # re-apply feed seeds/repairs
   sudo rsync -a /tmp/uploads/ /srv/lifedash/app/storage/uploads/ && sudo chown -R lifedash:lifedash /srv/lifedash/app/storage/uploads
   ```
4. Log in with your existing account. Auto-login links still work: import stores only a SHA-256 of each existing token, and the same link you already have matches that hash. Shared boards and files still need the same `APP_SECRET`.
5. Update any Dropbox app redirect URI to `{APP_URL}/api/storage/oauth/callback/dropbox`.

## Local development

```bash
cp .env.example .env            # DB_DRIVER=pgsql with DB_HOST=127.0.0.1, or DB_DRIVER=sqlite offline
php scripts/migrate.php
php -S 127.0.0.1:8080 -t public public/index.php
```

Tests:
```bash
composer install
vendor/bin/phpunit --testsuite unit
# PostgreSQL integration tests wipe the target DB — its name must end in _test:
LIFEDASH_TEST_PG_DB=lifedash_test LIFEDASH_TEST_PG_PASS=... vendor/bin/phpunit
php scripts/sql-lint-pgsql.php                        # every SQL string PREPAREd against PostgreSQL
cd services && pip install -e ".[dev]" && pytest -q
```

Tailwind and the CloudPad bundle are still built on the dev machine and committed (`npm run build:css`, `npm run build:cloudpad`); the server never runs npm.

## Package Tracking

Manage watches at `/packages`; active in-transit packages appear on the dashboard widget (add or remove it via **Edit layout** on the dashboard).

| Carrier | Live status on dashboard | Setup |
|---|---|---|
| UPS | Yes | Settings → Setup → Packages — [UPS Developer Portal](https://developer.ups.com) |
| FedEx | Yes | Settings → Setup → Packages, or `FEDEX_CLIENT_ID` / `FEDEX_CLIENT_SECRET` — [FedEx Developer Portal](https://developer.fedex.com) |
| DHL | Yes | Settings → Setup → Packages, or `DHL_API_KEY` — [DHL Developer](https://developer.dhl.com) (unified tracking API) |
| USPS | Link only | No API key; deep link to USPS tracking (recipient API requires shipper MID) |
| Amazon | Link only | No API key; optional custom order URL per watch |
| OnTrac | Link only | No API key |
| LaserShip | Link only | No API key |

Cron: `cron/fetch_packages.php` every 2 hours (`lifedash-job-packages.timer`). Config: `PACKAGE_POLL_MINUTES` (default 120), `PACKAGE_MAX_PER_USER` (default 10), `PACKAGE_PURGE_DAYS` (default 7). Set `PACKAGES_SANDBOX=true` for UPS CIE / FedEx sandbox during development.

### Package API

All routes require an authenticated session. POST bodies are JSON with `X-CSRF-Token` header.

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/packages` | List active watches (dashboard widget) |
| GET | `/api/packages?all=1` | List all incomplete watches (manager page) |
| POST | `/api/packages/create` | Add watch `{ "tracking_number", "carrier"?, "label"?, "external_url"? }` |
| POST | `/api/packages/{id}/update` | Update fields |
| POST | `/api/packages/{id}/delete` | Delete watch |

Carrier values: `auto`, `ups`, `fedex`, `dhl`, `usps`, `amazon`, `ontrac`, `lasership`.

## Cloud Clipboards API

All routes require an authenticated session. POST bodies are JSON with `X-CSRF-Token` header (or `_csrf` in form data).

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/clipboards` | List boards (`?pinned=1` for dashboard widget) |
| GET | `/api/clipboards/{id}` | Get content (`?since_version=N` for polling) |
| POST | `/api/clipboards/create` | Create board `{ "name", "pin_to_dashboard"? }` |
| POST | `/api/clipboards/{id}/save` | Save `{ "content", "version" }` — 409 on conflict |
| POST | `/api/clipboards/{id}/settings` | Update `{ "name"?, "pin_to_dashboard"?, "auto_save"? }` |
| POST | `/api/clipboards/{id}/delete` | Delete board |

Default boards on first use: **Main** (pinned), **Scratch**. Edit | Preview toggles client-side Markdown rendering (storage stays plain text).

Sharing: public links (`/share/clipboard/{token}`) and in-app user shares on each board.

### Files (Cloud clipboards → Files tab)

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/files` | List owner files + quota |
| GET | `/api/files/shared-with-me` | Files shared with this user |
| POST | `/api/files/upload` | Multipart upload (`file` field) |
| GET | `/api/files/{id}/download` | Download (owner or in-app share) |
| POST | `/api/files/{id}/delete` | Delete (owner only) |
| GET | `/api/files/{id}/shares` | List share links + users |
| POST | `/api/files/{id}/shares/link` | Create public link `{ "label"?, "expires_in"? }` |
| POST | `/api/files/{id}/shares/user` | Share with user `{ "identifier" }` |

Public download: `/share/file/{token}` · `GET /api/share/file/{token}/download`

Allowed types: JPEG, PNG, GIF, WebP, ZIP, EXE, MSI — max 50 MB (`FILES_MAX_BYTES`).

Expired public share links (clipboard, local file, cloud file) are purged daily by `cron/prune_share_links.php` after `SHARE_LINK_PURGE_HOURS` (default 24) beyond `expires_at`. Links with no expiry are kept until manually revoked.

## Spotify

Create an app at https://developer.spotify.com/dashboard and add the redirect URI exactly.

The dashboard is often opened by IP address. Spotify only accepts an HTTPS redirect, or `http://127.0.0.1` / `http://localhost`. Two ways to connect:

1. Set `SPOTIFY_REDIRECT_URI` to an HTTPS hostname that reaches this server, for example `https://dash.example.com/settings/spotify/callback`.
2. For a one-time connect, forward a local port over SSH and use `http://127.0.0.1:PORT/settings/spotify/callback`.

The in-browser player also needs the page itself on HTTPS or `http://127.0.0.1`. A plain `http://` IP address can sync playlists, but the Web Playback SDK will not start there.

**Settings → Setup → Spotify.** Client id, client secret (Replace), redirect URI, and sync interval in minutes. The redirect field suggests `https://<dashboard host>/settings/spotify/callback` from the Dashboard URL and has a copy button. Save. The playback key is generated on first use and stored outside the web root. Then **Settings → Spotify → Connect**.

The **Player** button in the dashboard header shows or hides the floating player on this browser immediately. Drag the grip in the player header. **Reset** returns it to the corner. It is on by default while a Spotify account is connected, and it stays on other pages until you turn it off. On a phone it starts as the small bar. The same button on Settings → Spotify follows that choice.

The player, the Now playing panel on Home, the Spotify widget, and the Music page all show the same song and take the same buttons: previous, play or pause, next, and thumbs up or down. The song is read every 5 seconds, right after a command, when a song ends, and when you come back to the tab. The next page opens on the song the last one showed. If Spotify does not answer, the last song known stays. A thumbs down means the same as on a playlist: the song goes on the do-not-use list, and it is taken off the playlist it is playing from when that playlist is yours. It does not skip the song. Music that plays in the dashboard's own tab stops when you change page, since each page loads fresh. Music on any other device keeps playing.

## API Keys

Weather, stocks, flights, packages, Spotify, Reddit, and X are saved on Settings → Setup. A value already in `.env` is used until that field is saved. Boot secrets (`APP_SECRET` and the database password) stay in the environment.

| Service | URL | Free Tier |
|---|---|---|
| OpenWeatherMap | https://openweathermap.org/api | 1,000 calls/day |
| Alpha Vantage | https://alphavantage.co | 25 requests/day |
| OpenSky OAuth2 | https://opensky-network.org/my-opensky/account | Free (rate limits) |
| FlightAware AeroAPI (optional) | https://flightaware.com/commercial/aeroapi | ~$5/mo personal credit |
| UPS Developer | https://developer.ups.com | Free (tracking API) |
| FedEx Developer | https://developer.fedex.com | Free (tracking API; link FedEx account for production) |
| DHL Developer | https://developer.dhl.com | Free tier varies (unified tracking API key) |

Link-only carriers (USPS, Amazon, OnTrac, LaserShip) require no API keys.

## News Sources

Built-in feeds (`feed_sources.category`):

| Category | Sources |
|---|---|
| Tech | How-To Geek, Slashdot, Lifehacker, Ars Technica, The Verge, Engadget |
| Developer | XDA Developers, DevNet Academy |
| Mobile | SamMobile, MacRumors |
| Hardware | Tom's Hardware, AnandTech (archive — site stopped publishing 2024) |
| Enterprise | IT Pro, TechRadar Pro, TechRepublic |
| Microsoft | Windows Central, Petri, Thurrott.com, Neowin, Ask Woody, Scott Hanselman |
| Broadcast | TV Technology, NAB News |
| News | NewsNation, CBS, ABC, NBC, Fox, CNN, Newsweek, Washington Examiner, WSJ, BBC World |
| Tesla/EVs | Not a Tesla App, Teslarati, Electrek, InsideEVs |
| AI/Development | Anthropic News, Pragmatic Engineer, GitHub Blog, Cursor Changelog, GetStream AI News, xAI News |

Default dashboard pins (new users): tech + developer + mobile + hardware + enterprise (IT Pro, TechRadar Pro) + broadcast + NewsNation. Mainstream news, Microsoft, Tesla/EVs, and AI/Development feeds are opt-in on `/settings/feeds`. Run `php scripts/migrate.php` after deploy to seed new sources and repair categories.

## Todo lists

A reminder at 8:00 AM (server time zone) names what is due today and what is overdue. It is sent once a day by `cron/jarvis_routines.php` (`lifedash-job routines`), and not after noon. Turn it off in the Todos settings drawer.

Grid dashboard widget + full page at `/todos`. Default lists: Work, Personal, Home.

| Feature | Location |
|---|---|
| Quick check-off + add | Dashboard widget |
| Notes, links, archive, assign | `/todos` |
| List tabs, share, dashboard pin | `/settings/todos` |

## Roadmap

life-dashboard phases use an **L** prefix to avoid confusion with personal-dashboard's Phases 1–8 (all complete: foundation, widgets, RSS, clipboards/flights/pings/stocks, settings, packages/clock/files, todos, CloudPad).

- [x] **L0 — Foundation:** PostgreSQL driver + baseline schema, SQLite importer, SQL lint, Ubuntu 26.04 deploy kit (Apache/PHP-FPM/PostgreSQL/systemd timers), encrypted secrets, backups, LAN HTTPS + Cloudflare Tunnel, Python services foundation, CI
- [x] **L1 — Core platform:** metrics/datapoints, versioned widget grid (drag/resize/add/configure/rollback), native renderers, habits + mood, `/api/v1`, realtime push (LISTEN/NOTIFY → WebSocket), existing widgets ported onto the grid
- [x] **L2 — MCP v1:** scoped bearer tokens, audit log, `/api/v1` for session or token, Python MCP server on `0.0.0.0:8765` (`/mcp`), generated agent prompt
- [x] **L3 — Life tracking:** sleep, steps, exercise, weight, travel day; Health Connect ingest; Home Assistant webhook
- [x] **L4 — Second brain:** Markdown vault (`/brain`), tree, revisions, backlinks, full-text and optional Ollama semantic search, 3D brain of folder nebulas (`/brain/graph`) that fires from the audit log
- [x] **L5 — Money visibility:** accounts, CSV import (Monarch-style), spending and net-worth widgets, weekly review page in the vault
- [x] **L6 — Investing observer:** read-only positions and activity (Robinhood CSV), public Polymarket wallet refresh, scorecard widget. No order placement
- [x] **L7 — Custom widgets:** sandboxed iframe (`sandbox="allow-scripts"`, no parent access), `window.__DATA__` for attached metrics

## Phone app and Strava

Samsung Health stays on the phone. The Android app in `android/health-bridge/` reads Health Connect and posts to `POST /api/v1/health/ingest`. **Load older data** in the app goes back as far as Health Connect does. Anything older comes from a Samsung Health export: on Settings → Health, pick the zip under Samsung Health history, look over what was found, and import it. The browser reads the zip, so the file is not uploaded. It brings in steps, distance, calories, floors, sleep with stages, heart rate (one row a day), HRV, blood oxygen, skin temperature, weight and body composition, blood pressure, glucose, workouts, and water. Food, stress, and snoring are not imported. Strava starts with the last 90 days, and **Import all history** beside it brings in the rest from Strava itself, so there is no file. **Open dashboard** opens the web app. Water shows in the unit picked on Settings → Health (oz, ml, or L), on every page, the phone app, and its widget. It also logs water, AG1, coffee, bowel movements, pee, and meals, starts and rings timers, shows dashboard notifications, todos, and the shopping list, and has widgets for water, the bowel log, the pee log, timers, and the lists. A newer GitHub Release shows an in-app update. It saves text, links, and photos shared from other apps, reports its location when that is turned on, and says when the dashboard has not answered for 15 minutes. Behind Cloudflare Access it needs `/api/v1/health/ingest`, `/api/v1/health/water`, `/api/v1/health/bowel`, `/api/v1/timers`, `/api/v1/notifications`, and `/api/v1/phone` with the paths under them. Create the token on Settings → Health. Strava's client id, secret, and webhook verify token are on that same page. Sideload and signing steps are in `android/health-bridge/README.md`.

**Trend** on Health draws one metric over 7, 30, or 90 days, a year, or everything stored, as weekly or monthly averages on the long ranges, with a table by year. Workouts from every source are added up there.

**Where a number came from** is beside it on Health and Fitness: the app's name (Withings, Keto-Mojo, Samsung Health, and so on), Typed in, or Strava. Health Connect alone means that the phone did not send the app. Preferred sources on Settings → Health lists the apps seen, and picks whose reading counts when two have one. Health Connect has no ketone type, so ketones do not come from the phone.

**Pee log** (`/health/bathroom`) saves the time with one tap, and color, amount, urgency, pain, blood, and notes after. It shows trips per day and at night beside the day's water, the longest wait, and a note when blood, pain, or three dark ones in a row were logged. Night is the sleep the phone sent, or 11 PM to 6 AM without one.

**Food log** (`/health/meals`) lists meals by day with their time, nutrition, and the glucose readings of the 4 hours after. A recent meal is one tap. A Pantry recipe brings its protein. **Estimate with AI** asks Ollama on your server and nothing else. An estimate does not count until you tap **Looks right**; after that its protein counts toward the Fitness target. A meal that an app also sent through Health Connect counts once.

**Bowel log** (`/health/bathroom?log=bowel`) records a Bristol type from 1 to 7 with one tap, and the time, tags, and notes after. It shows the time since the last one, the count and average type over 7 days, and 30 days by type with gaps of 3 or more days marked. A note appears after more than 3 days, or when blood is tagged. AG1 and coffee are on Health and on Home's Quick log. AG1 is once a day, and it and the first two coffees of a day count as water. Their serving sizes are on Settings → Health, 8 oz each to start.

## MCP

`lifedash-mcp` listens on `0.0.0.0:8765` unless MCP bind is Loopback only. The registry has 763 tools, 788 with aliases. Twenty-five old names stay as aliases (`read_page` → `get_page`, `brief_me` → `get_daily_briefing`, and the rest in `services/lifedash/tool_aliases.py`). A call needs a valid key, that key's scopes, and the user id on the key.

Scopes are `{area}:read` or `{area}:write`. `read`, `write`, and `*` cover the core areas. They do not grant `health:write`, `fitness:write`, `strava:read`, `strava:write`, homelab scopes, `agents:*`, `fs:*`, `repos:*`, `pages:bulk`, `system:read`, or `system:deploy`. Homelab scopes are `sonarr`, `radarr`, `prowlarr`, `qbittorrent`, `unraid`, `jellyfin`, and `plex`. Write includes read for that same service.

Anything a person can see or do on a page has an MCP tool. `services/tests/test_ui_parity.py` fails when a PHP API route has no tool and no written reason. Files and storage, preferences, the tunnel, feeds, and bookmark icons still work only in the browser.

Ollama, Hermes, and OpenCode are reached through this MCP. `deploy_status`, `deploy_log`, and `deploy_update` queue an update of `main` through the deploy spool. `deploy_update` needs `system:deploy`, `confirm_sha` equal to `origin/main`, and **Allow MCP updates** on Settings → System. Details: [docs/deploy/self-update.md](docs/deploy/self-update.md).

## Platform API (`/api/v1`)

Session-authenticated JSON (every POST needs the `X-CSRF-Token` header). Errors: `{"error", "fields"}` with 422 / 404 / 400. Scoped bearer tokens use the same handlers.

| Method | Path | Purpose |
|---|---|---|
| GET/POST | `/api/v1/metrics` | List (`?kind=`, `?archived=1`) / create `{name, kind, unit?, key?, config?}` |
| GET · POST | `/api/v1/metrics/{id}` · `/update` · `/archive` | Read · rename/config · archive/restore (kind and key are immutable) |
| POST | `/api/v1/metrics/reorder` | `{ids:[…]}` |
| GET/POST | `/api/v1/metrics/{id}/datapoints` | List (`from`, `to`, `limit`) / record `{value, ts?, date?, note?, dedupe_key?}` |
| GET | `/api/v1/metrics/{id}/series` | `bucket=day\|week\|month`, `agg=avg\|sum\|min\|max\|count\|last`, `from`, `to` |
| POST | `/api/v1/datapoints/{id}/delete` | Delete one entry |
| GET · POST | `/api/v1/habits` · `/api/v1/habits/{id}/toggle` | Summary (streaks, week counts, history) · toggle `{date?}` (last 30 days) |
| GET | `/api/v1/widget-types` | Type catalogue with config schemas |
| GET/POST | `/api/v1/widgets` | List / create `{type, title?, config, x?, y?, w?, h?}` |
| GET | `/api/v1/widgets/{id}` · `/data` · `/revisions` | Definition · rendered data · version history |
| POST | `/api/v1/widgets/{id}/update` · `/rollback` · `/delete` | `{title?, config?}` · `{version}` · — |
| POST | `/api/v1/layout` | `{items:[{id,x,y,w,h}]}` (12-column grid) |
| GET | `/api/v1/realtime/token` | 120 s WebSocket ticket |
| GET | `/api/v1/home/briefing?view=1` | Home briefing HTML for a signed-in browser; JSON for a bearer client |
| GET/POST | `/api/v1/timers` | List and create timers |
| GET/POST | `/api/v1/health/water` | Today's water total and taps |
| GET/POST | `/api/v1/notifications` | Dashboard notifications; `?phone=1` is the phone list |
| GET | `/api/v1/trips/travel` | Travel board |

Metric kinds: `habit` (0/1, one per local day), `scale` (integers min–max, default mood 1–5), `number`, `duration` (seconds). Dates are local to `APP_TIMEZONE`; timestamps are stored UTC.

## Security Notes

- Auto-login tokens are 64-character random hex strings. The database stores only their SHA-256, the same way API tokens are stored. A link you already have keeps working.
- All sessions are HMAC-validated against `APP_SECRET`
- CSRF tokens on all state-mutating forms
- Secrets are encrypted at rest with `systemd-creds` (TPM2 when available); plaintext exists only in `/run` (tmpfs)
- No database password: PHP and Python connect over the Unix socket with peer auth as the `lifedash` OS user
- PostgreSQL listens on localhost only; UFW admits 22/80/443 from the LAN and explicitly allowed subnets (Teleport) only
- Port 80 redirects everything except loopback (cloudflared, on-box checks) to HTTPS; HSTS on :443
- The public tunnel serves the dashboard on `dash.<domain>` and MCP on `mcp.<domain>`. Forwarded HTTPS is trusted only from localhost. Plain HTTP MCP stays on until Settings → AI connections turns it off. MCP bind is set on Settings → Setup and applies after Restart MCP service
- Integration keys saved on Settings → Setup are encrypted in `settings_registry` and overlay the environment for that process. A saved secret is shown masked
- `lifedash-deploy` takes a pre-migration `pg_dump` to `/var/backups/lifedash` before migrations. MCP `deploy_update` writes a spool file; `lifedash-deploy.path` runs the same script with `--confirm-sha`
- Code is `root:lifedash` read-only to the app; only `storage/` is writable; Apache (www-data) can read `public/` only
- Offsite backups are restic-encrypted client-side and include the decrypted secrets (needed for restore)
- `.env`, `storage/` and code outside `public/` are blocked by Apache even if a rewrite misfires
- Realtime: the WebSocket only accepts an HMAC ticket (120 s, derived key from `APP_SECRET`) sent as the first frame — never in the URL; each socket receives only its own user's events; the push service binds 127.0.0.1
