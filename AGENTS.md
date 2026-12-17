# Agents

Self-hosted life dashboard. PHP renders pages, vanilla JS and plain CSS run in the browser, PostgreSQL stores data, and `services/` is the Python package (MCP, sync, realtime).

## Map

- `public/` — web root. `public/index.php` is the front controller. Vault client is `public/assets/js/brain.js`. Shared widget CSS is `public/assets/css/lifedash.css`. Feature sheets (`vault.css`, `vault-editor.css`, and the rest of `Stylesheets::app()`) load after it. Edit those in place; no build.
- `templates/` — PHP pages. The vault page is `templates/brain.php` (`#brain-title`).
- `src/` — PHP, namespace `Dashboard\`. Vault domain is `src/Knowledge/` (`PageService`, folders, wikilinks, redline). JSON API is `src/Api/`.
- `services/` — Python package `lifedash` (`mcp_server.py`, sync workers, realtime push). Tests live in `services/tests/`.
- `resources/` — Tailwind source (`resources/css/tailwind.css`). Commit the built file `public/assets/css/tailwind.css` after `npm run build:css`.
- `database/pgsql/` — versioned SQL migrations.
- `tests/` — PHPUnit under `tests/Unit` and `tests/Integration`. Vault JS checks are `tests/js/`.
- `scripts/` — migrate, seed, SQL lint. `deploy/` and `cron/` are for the home server.

## Run and test

```bash
composer install
vendor/bin/phpunit --testsuite unit
node --test tests/js/*.cjs
```

PostgreSQL integration tests need `LIFEDASH_TEST_PG_DB` ending in `_test`. Python: `cd services && pip install -e ".[dev]" && pytest -q`. Run `npm run build:css` only after a Tailwind class change.

More detail is in `README.md`. Cloud-agent setup is in `.cursor/CLOUD.md`.

## Plaid

Bank balances use Plaid. Keys are not environment variables. On the [Plaid dashboard](https://dashboard.plaid.com/developers/keys), create a key for Sandbox while trying the connection, then Development or Production when the institution should be the real one. On Money, enter the client id, the secret, and that environment, then click Link and sign in at the bank. Map each Plaid account onto a dashboard account before Refresh. The access token stays encrypted and is not shown again. `cron/sync_plaid.php` (`lifedash-job plaid`) repeats the sync every 3 hours.

The Stocks page also pulls a Google Sheet (Watchlist, Commodities, Play Account). The sheet is read-only. On Settings → Stocks sheet, paste a service-account JSON key and the spreadsheet id. Both stay encrypted, and the key is masked. Until the key is saved, sync reports `configured: false` and skips. When it is connected, `GET /stocks` returns the full sheet instead of the seeded symbol list. `cron/sync_stock_sheet.php` (`lifedash-job stocksheet`) runs on weekdays from 8:30 through 15:30 America/Chicago. Scopes are the existing `stocks:read` and `stocks:write`.

## Projects

Hubs live at `/projects`. Each hub points at GitHub repos, vault pages, Dropbox paths, links, and snippets. Those files stay where they are. Todos stay on `/todos`. The board view groups them by status and can filter or group by project. Scopes are `projects:read` and `projects:write`. Moving a card uses `todos:write`. Writes are stored in `audit_events`.

## MCP

Homelab apps are reached by the URL saved on Settings → Homelab. API keys, the Plex token, and the qBittorrent password and API token are encrypted and shown masked. qBittorrent auth is `none` (no login, for a whitelist bypass), `password`, or `token` (`Authorization: Bearer`, qBittorrent 5.2.0 or newer). A saved config with no mode stays `password`. Jellyfin's optional user is a name from `/Users`; blank uses the first administrator. If Jellyfin's Networking Base URL is set, that path belongs on the dashboard URL, and a trailing `/web` is not. Jellyfin 10.11 is sent `Authorization: MediaBrowser Token`; `X-Emby-Token` is added only after a 401. They are not environment variables. Scopes are per service: `sonarr:read` and `sonarr:write`, and the same pair for `radarr`, `prowlarr`, `qbittorrent`, `unraid`, `jellyfin`, and `plex`. `read`, `write`, and `*` do not grant them, and an existing key does not gain them until they are added on Settings → AI connections. Write includes read for that same service. Deletes, stopping or restarting a container, stopping a VM, and stopping the array are refused unless `confirm` is true. Unraid reboot and shutdown are not in the official GraphQL API, so they are not offered. Every write is stored in `audit_events`. The page is `/homelab`.

Wake Hub is a separate LAN power service. Settings → Wake Hub stores its base URL and bearer token. The token is encrypted and shown masked. The dashboard calls Wake Hub's REST API for devices, AMT, PDUs and outlets, plugs, JetKVM, UPS, and Roku. Plug status includes `power_w` when the plug reports it, `power_w_at` for that reading, and firmware on a Shelly. `GET /api/v1/wakehub/devices/plug:2/power-log` reads Wake Hub's power log (`since` inclusive, `until` exclusive, `limit`, `offset`, `newest=true` for the newest page). `points_total`, `rollups_total`, and `has_more` are passed through when Wake Hub sends them. The dashboard does not store a second copy. The MCP tool is `wake_hub_plug_power_log`. `GET /api/v1/wakehub/salvos` lists salvos and `POST /api/v1/wakehub/salvos/{slug}/run` runs one. A run needs confirm and writes one audit event. Salvos are edited in Wake Hub. A target id keeps its collection (`amt:4`, `pdu:1:3`). A bare number is still a Wake-on-LAN device. Nothing assumes a host or a port. Wake Hub's own default port is 8765, the same port as `lifedash-mcp`, so the two processes cannot share that port on one host. Scopes are `wakehub:read` and `wakehub:write`. `append_page` adds text under a heading or at the end of a vault page while the row is locked. `patch_page` mode `replace` changes one match or every match in the body under that same lock. `vault_find_replace` previews a folder or the whole vault and applies only with confirm and the plan_token from that preview. A page whose version changed is skipped. Vault scope is `pages:bulk`, which read, write, `*`, and `pages:write` do not grant. `write_page` accepts optional `expected_updated_at` or `expected_version` and returns `stale_write` instead of overwriting when they do not match. Page 91 (Vault Changelog) refuses `write_page` unless `expected_version` is set. `get_page_meta` returns version, updated_at, title, and folder without the body. `changelog_add` adds one idempotent line under today's date on page 91. `changelog_archive` previews older date sections and moves them only with confirm and the preview plan_token. Pages have no owner column; `last_editor` is the last writer. The 60-per-minute MCP error (`-32029`) includes retry-after seconds.

Health Connect samples arrive from the Android bridge in `android/health-bridge/`. Samsung Health writes on the phone, and the app posts `POST /api/v1/health/ingest` with a bearer token minted on Settings → Health. That token is `health:write` only. `read`, `write`, and `*` still grant `health:read`. They do not grant `health:write`, `strava:read`, or `strava:write`. Strava's client id, client secret, and webhook verify token are Settings fields. The secret and the tokens stay encrypted and masked. Connect uses `read,activity:read_all`. The callback is `/strava/callback` and the webhook is `/api/v1/strava/webhook`. `cron/sync_strava.php` (`lifedash-job strava`) polls every 30 minutes when the webhook is not the only path. Daily steps, sleep, resting heart rate, and weight fold into the existing `health_daily` and `health_points` rows. Strava activities are `health_workouts` with `authority` `strava`.

Assist answers a routine question without a model, then falls through the provider order on Settings → Assist. Ollama is first and on by default. Grok and an OpenAI-compatible URL are off until they are saved. A rate limit, error, offline provider, or a full local slot is skipped. The turn stores the provider and the fallback reason. Local concurrency defaults to 1. Voice uses the browser speech APIs, or optional local speech URLs on that same page. Secrets stay encrypted. MCP tools are `command_route`, `assist_ask`, `assist_settings`, and `assist_configure`. Scopes are `assist:read` and `assist:write`. Host status still needs `system:read` or an admin session. Unraid, Jellyfin, and Plex still need those scopes or an admin session.

The Agents page (`/agents`) shows one status card for OpenCode, Ollama, and Hermes, plus a session and cost log. OpenCode jobs (code, read-only review, preflight) stay queued until confirm is true. The web UI is `127.0.0.1` only: LAN or UniFi Teleport with `ssh -L`, not OpenTunnel and not a Cloudflare tunnel. Settings → AI connections stores the binary, `ollama/` model, local port, concurrency cap (default 1, max 4), and the web password. The password is encrypted and masked. MCP tools are `agents_status`, `agent_activity_list`, `agent_activity_record`, `opencode_queue_job`, `opencode_approve_job`, and `opencode_reject_job`. Approve needs `agents:write` and `confirm`. Reads use `agents:read`. Writes land in `audit_events`.

`lifedash-mcp` listens on `0.0.0.0:8765` unless `MCP_BIND=loopback`. Plain HTTP off returns 403 and does not move that socket. `tools/list` with no cursor returns every registered tool. A cursor asks for one page. The list is not filtered by scope. A call still needs a valid key, that key's scopes, and the user id on the key. Session-only routes and `system:deploy` stay as they were. Those calls are written to `audit_events`. Settings → AI connections (`/settings/agents`) is where a person sets a key's scopes and revokes it. Settings → Audit (`/settings/audit`) is read-only. `get_audit_log` reads the same log. Token create, edit, and revoke stay on a signed-in browser session.
