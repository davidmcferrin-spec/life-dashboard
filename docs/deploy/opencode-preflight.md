# Pre-flight and the local OpenCode server

`setup.sh`, `deploy/provision.sh`, and `deploy/bin/lifedash-deploy` all run `lifedash-local-agents-ensure`. That installs the read-only reviewer next to the interactive OpenCode config and copies `opencode-serve.service`. The unit is left stopped. A missing password file does not fail deploy.

| Installed path | Source | Notes |
| --- | --- | --- |
| `/etc/lifedash/opencode/` | created, then merged | Interactive config directory. `lifedash:lifedash`, mode 2750. File `opencode.json` is mode 0640. `/etc/lifedash` stays root-owned and is not writable by the pool. |
| `/etc/lifedash/opencode-review/` | `deploy/opencode-review/` | Reviewer config. Mode 0750, files 0640, `root:lifedash`. Not written by the settings sync. |
| `/usr/local/bin/lifedash-preflight` | `deploy/bin/lifedash-preflight` | Executable. |
| `/var/lib/lifedash/preflight` | created | State directory, `lifedash:lifedash`, mode 0750. |
| `/etc/systemd/system/opencode-serve.service` | `deploy/systemd/opencode-serve.service` | Installed and daemon-reloaded. Not enabled or started. |
| `/etc/lifedash/opencode-serve.env.example` | `deploy/opencode-review/opencode-serve.env.example` | Template only. |

`/etc/lifedash/opencode/opencode.json` is the interactive CLI config. PHP-FPM for this app runs as `lifedash` (the pool in `deploy/php/lifedash-pool.conf`), and `opencode-serve.service` runs as the same user, so the directory is `lifedash:lifedash` mode 2750. That lets the pool create a temporary file and `rename` it into place. `www-data` is not given write access, and `/etc/lifedash` itself stays mode 0755 and root-owned. A regular file at the previous path `/etc/lifedash/opencode.json` is copied once, and only when the new file is absent. Deploy then merges `lifedash_opencode_config` into the new file. Symlinks on `/etc/lifedash`, the dedicated directory, the legacy file, and the destination are refused. The reviewer install does not touch either file. The reviewer is a separate directory so a repo cannot redefine it: preflight sets `OPENCODE_CONFIG_DIR=/etc/lifedash/opencode-review` and `OPENCODE_DISABLE_PROJECT_CONFIG=1`. That directory stays `root:lifedash`.

## Serve unit

`opencode serve` binds `0.0.0.0:4096` and reads `OPENCODE_SERVER_PASSWORD` from `/etc/lifedash/opencode-serve.env` (mode 0640, filled on the host from the password manager). Copy the example, set the password, then:

```bash
sudo systemctl enable --now opencode-serve
```

On the LAN, open `http://<lan-host>:4096` and sign in with basic auth. This machine still reaches it at `http://127.0.0.1:4096`. `deploy/provision.sh` allows TCP 4096 from the detected LAN CIDR and any `--allow-cidr`, the same sources as ports 22, 80, and 443. `0.0.0.0/0` and `::/0` are refused for that port. A later deploy adds the same allow when UFW is already active and a non-wildcard LAN CIDR is known, and it restarts `opencode-serve` when the service is running and the unit changed, including when that file was already copied earlier in the same deploy. If UFW is active and no safe CIDR can be found, deploy prints a warning and does not open the port. Do not publish the port with cloudflared or OpenTunnel. Ollama stays on `127.0.0.1:11434`. The interactive config at `/etc/lifedash/opencode/opencode.json` keeps `server.hostname` on `127.0.0.1`; the unit's `--hostname` is what opens the LAN listener. The dashboard port is 4096. Settings refuses any other value.

The unit's `EnvironmentFile=` is required, so a start without that file fails closed. `ExecStartPre` also refuses a file whose `OPENCODE_SERVER_PASSWORD` is empty. Deploy never starts the unit, which is why a missing file does not fail deploy.

The working directory is `/srv/dev/sandbox`. The leading `-` on `WorkingDirectory` means a missing directory does not fail the start with `200/CHDIR`. `HOME` stays `/var/lib/lifedash/opencode`, and `ReadWritePaths` still includes that directory and `/srv/dev`. `lifedash-perms` creates the sandbox (mode 2775, group `lifedash`) before `provision.sh` or `lifedash-deploy` installs or restarts the unit.

## Running preflight

```bash
lifedash-preflight --repo /srv/dev/<repo> --pr <N> --ci-run <ID> \
  --reviewed-head <last reviewed sha> --changes "<short change list>"
```

Checks run in a detached worktree of the exact head, under `nice -n 10`. One run holds `/var/lib/lifedash/preflight/preflight.lock`. When checks are green, `opencode run --agent pr-reviewer --format json` reviews the diff. The command does not pass `--auto`. `OPENCODE_PERMISSION` repeats the read-only set in case the agent name is missing.

Exit codes: 0 checks green (review ran or was skipped), 1 checks failed, none ran, or a needed tool is missing, 2 usage or setup, 3 lock timeout, 4 review failed or invalid.

`--no-review` skips OpenCode after the checks. `--allow-no-checks` lets a diff with no matching checks stay green.

The reviewer agent uses `mode: all`. In OpenCode 1.19.5, `opencode run --agent` refuses a `subagent` and falls back to the default agent, which can edit. `mode: all` keeps the named agent. If stderr contains `Falling back to default agent`, the record status is `wrong_agent` and the run exits 4.

Permissions deny every tool except `read`, `glob`, `grep`, and `list`. `*.env` and `*.env.*` are denied. `*.env.example` may be read.

## State directory

Override the root with `PREFLIGHT_STATE_DIR`. The dashboard reads these files. It does not write them and it does not start OpenCode for a preflight run.

```
/var/lib/lifedash/preflight/
  preflight.lock                 flock held for the whole run
  latest-<repo>                  symlink to the newest run dir for that repo
  runs/<run_id>/
    record.json                  schema preflight.run.v1
    summary.md                   check results and the first-pass review
    diff.patch                   merge base to head
    diff.stat                    git diff --stat
    changed-files.txt            git diff --name-status
    range-diff.txt               range-diff since the last reviewed head, or the initial note
    checks.jsonl                 one check result per line
    check-<name>.log             full output of each check
    review-prompt.txt            prompt sent to OpenCode, only when the review ran
    review.txt                   reviewer text extracted from the event stream
    opencode-events.jsonl        opencode run --format json events
    opencode-stderr.log          OpenCode warnings, including agent fallback
  worktrees/<run_id>/            temporary detached worktree, removed when the run ends
```

`run_id` is `<UTC timestamp>-<repo>-<head sha first 8>`.

## Run record: preflight.run.v1

```json
{
  "schema": "preflight.run.v1",
  "run_id": "20261217T204333Z-example-2ce8d887",
  "kind": "preflight",
  "repo": "example",
  "repo_path": "/srv/dev/example",
  "pr": 29,
  "base": "origin/main",
  "merge_base": "<sha>",
  "head_sha": "<full sha>",
  "ci_run_id": "50143518948",
  "last_reviewed_head": null,
  "changes": ["frame-accurate remux", "remove unused constants"],
  "started_at": "2026-12-17T20:43:33Z",
  "finished_at": "2026-12-17T20:51:02Z",
  "checks": {
    "status": "green",
    "results": [
      {"name": "pytest", "status": "pass", "exit_code": 0, "seconds": 41, "log": "<path>"}
    ]
  },
  "review": {
    "status": "done",
    "verdict": "FINDINGS",
    "agent": "pr-reviewer",
    "model": "ollama/lifedash-coder",
    "session_id": "ses_...",
    "tokens": {"input": 18240, "output": 612},
    "cost_usd": 0,
    "tool_calls": 9,
    "tool_errors": 0
  },
  "artifacts": {
    "dir": "<run dir>",
    "diff": "<run dir>/diff.patch",
    "stat": "<run dir>/diff.stat",
    "changed_files": "<run dir>/changed-files.txt",
    "range_diff": "<run dir>/range-diff.txt",
    "summary": "<run dir>/summary.md",
    "review": "<run dir>/review.txt",
    "events": "<run dir>/opencode-events.jsonl"
  }
}
```

- Timestamps are UTC ISO 8601.
- `pr`, `ci_run_id`, and `last_reviewed_head` are null when not passed.
- `checks.status`: `green`, `failed` (a check exited non-zero), `incomplete` (a tool the diff needs is not installed), `no_checks` (nothing matched).
- `checks.results[].status`: `pass`, `fail`, `skipped`.
- `review.status`: `done`, `skipped` (checks not green, or `--no-review`), `unavailable` (OpenCode binary missing), `error` (non-zero exit or timeout), `wrong_agent` (OpenCode fell back to the default agent), `unparsed` (no `REVIEW_BEGIN` / `REVIEW_END` block).
- `review.verdict`: `PASS`, `FINDINGS`, or null.
- `cost_usd` is 0 for local Ollama. The field stays so a later cloud session can share the schema.
- The record is written once, at the end of the run. A run directory without `record.json` is still running or was killed.

## Checks

- Python: `ruff check` and `ruff format --check` only when the repo configures ruff. `pytest` when the diff has tests and pytest imports. `unittest` when the repo has `test/` and no `tests/` and the Makefile mentions unittest.
- PHP: `php -l` on PHP files outside `vendor` and `node_modules`. `pint --test` when `vendor/bin/pint` exists. Then `phpunit`, `tests/run.php`, or `test/test_*.php`.
- JavaScript: `node --check`, skipping bundles and minified files. `node --test tests/js/*.cjs` when those files exist.
- Shell: `bash -n` on tracked shell scripts. `shellcheck -x` when `shellcheck` is installed.

A missing tool for a language the diff touches is `incomplete`, not green.

## Dev job shape

Jobs started later from the Agents page can use the same directory and the same field names. One file per job, `/var/lib/lifedash/preflight/jobs/<job_id>.json`:

```json
{
  "schema": "devjob.run.v1",
  "job_id": "<id>",
  "kind": "dev",
  "repo": "example",
  "branch": "cursor/...",
  "pr": null,
  "head_sha": null,
  "requested_by": "dashboard",
  "status": "queued",
  "agent": "build",
  "model": "ollama/lifedash-coder",
  "session_id": null,
  "started_at": "...",
  "finished_at": null,
  "tokens": {"input": 0, "output": 0},
  "cost_usd": 0,
  "diff_path": null,
  "log_path": null
}
```

`status` is one of `queued`, `running`, `waiting_approval`, `done`, `failed`, `stopped`. This deploy does not write those files. Dev jobs that call Ollama should take `preflight.lock` so they do not run beside a preflight review.

Session text and token counts come from the OpenCode CLI (`opencode session list`, `opencode export`, `opencode stats`), not from opening the session database in PHP.
