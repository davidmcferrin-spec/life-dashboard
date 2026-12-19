#!/usr/bin/env bash
# Preflight argument checks, the read-only reviewer config, the run record, and install idempotency.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
# shellcheck source=deploy/lib/local-agents.sh
source "$root/deploy/lib/local-agents.sh"

fail() { echo "FAIL: $*" >&2; exit 1; }

preflight=$root/deploy/bin/lifedash-preflight
cfg=$root/deploy/opencode-review/opencode.json
unit=$root/deploy/systemd/opencode-serve.service
[[ -x $preflight ]] || fail "lifedash-preflight must be executable"

bash -n "$preflight"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

set +e
"$preflight" -h >"$tmp/help" 2>"$tmp/help.err"
help_code=$?
"$preflight" >"$tmp/none" 2>"$tmp/none.err"
none_code=$?
"$preflight" --repo >"$tmp/novalue" 2>"$tmp/novalue.err"
novalue_code=$?
"$preflight" --bogus >"$tmp/bogus" 2>"$tmp/bogus.err"
bogus_code=$?
mkdir -p "$tmp/notgit"
"$preflight" --repo "$tmp/notgit" >"$tmp/notgit.out" 2>"$tmp/notgit.err"
notgit_code=$?
set -e
[[ $help_code -eq 0 ]] || fail "help should exit 0"
[[ $none_code -eq 2 ]] || fail "missing --repo should exit 2"
[[ $novalue_code -eq 2 ]] || fail "--repo without a value should exit 2"
[[ $bogus_code -eq 2 ]] || fail "unknown argument should exit 2"
[[ $notgit_code -eq 2 ]] || fail "a non-git path should exit 2"
grep -q 'preflight: --repo is required' "$tmp/none.err" || fail "missing --repo message"
grep -q 'needs a value' "$tmp/novalue.err" || fail "missing value message"

jq -e '
  .permission["*"] == "deny"
  and .permission.read["*"] == "allow"
  and .permission.read["*.env"] == "deny"
  and .permission.read["*.env.*"] == "deny"
  and .permission.read["*.env.example"] == "allow"
  and .permission.glob == "allow"
  and .permission.grep == "allow"
  and .permission.list == "allow"
  and (.permission | keys | map(select(. != "*" and . != "read" and . != "glob" and . != "grep" and . != "list")) | length) == 0
  and .agent["pr-reviewer"].mode == "all"
  and .agent["pr-reviewer"].permission == .permission
' "$cfg" >/dev/null || fail "reviewer opencode.json is not read-only"
grep -q 'mode: all' "$root/deploy/opencode-review/agents/pr-reviewer.md" || fail "agent file must set mode all"
grep -F -q '"*": deny' "$root/deploy/opencode-review/agents/pr-reviewer.md" || fail "agent file must deny by default"
grep -q 'pr-reviewer.prompt.md' "$cfg" || fail "config must point at the prompt file"
grep -q 'OPENCODE_PERMISSION' "$preflight" || fail "preflight must set a permission overlay"
grep -F -q '"*":"deny"' "$preflight" || fail "permission overlay must deny by default"
grep -q 'OPENCODE_DISABLE_PROJECT_CONFIG=1' "$preflight" || fail "a repo must not redefine the reviewer"
if grep -n -E 'opencode( run)? .*(^|[[:space:]])--auto([[:space:]]|$)' "$preflight" >/dev/null; then
    fail "preflight must not pass --auto"
fi
grep -q '0.0.0.0' "$cfg" && fail "reviewer config must not publish 0.0.0.0"
printf '%s\n' "$(lifedash_opencode_config)" | grep -q 'pr-reviewer' && fail "interactive config must not pin the reviewer"

grep -q -- '--hostname 0.0.0.0' "$unit" || fail "serve unit must bind the LAN"
grep -q -- '--port 4096' "$unit" || fail "serve unit must use port 4096"
grep -q -- '--hostname 127.0.0.1' "$unit" && fail "serve unit must not bind loopback only"
# shellcheck source=deploy/lib/ollama.sh
source "$root/deploy/lib/ollama.sh"
lifedash_ollama_bind_ok "$(lifedash_ollama_dropin)" || fail "ollama stays on loopback"
grep -F -q 'to any port 4096 proto tcp' "$root/deploy/provision.sh" || fail "ufw must allow 4096 from the LAN CIDR"
grep -q 'lifedash_opencode_cidr_wildcard' "$root/deploy/provision.sh" || fail "provision must reject a wildcard OpenCode source"
if grep -q '4096' "$root/deploy/cloudflared/config.yml.template" "$root/deploy/bin/lifedash-cloudflared" "$root/deploy/systemd/cloudflared.service"; then
    fail "cloudflared must not publish 4096"
fi
grep -q 'User=lifedash' "$unit" || fail "serve unit must run as lifedash"
grep -q 'EnvironmentFile=/etc/lifedash/opencode-serve.env' "$unit" || fail "serve unit must require the password file"
grep -q '^Environment=OPENCODE_CONFIG=/etc/lifedash/opencode/opencode.json$' "$unit" || fail "serve unit must read the dedicated config"
grep -q 'test ! -L /etc/lifedash/opencode' "$unit" || fail "serve unit must refuse a symlink config directory"
# shellcheck disable=SC2016 # the dollar is the unit line, not a shell expansion
grep -F -q 'ExecStartPre=/bin/sh -c '"'"'test -n "${OPENCODE_SERVER_PASSWORD:-}"'"'"'' "$unit" || fail "serve unit must refuse an empty password"
if grep -q -i -E 'cloudflare|opentunnel' "$unit" "$cfg"; then
    # The unit comment names both so an operator does not add them.
    grep -q 'No OpenTunnel, no Cloudflare tunnel' "$unit" || fail "serve unit must refuse a tunnel"
fi

if grep -R -n -E 'systemctl (enable|start)[^\n]*opencode-serve' \
    "$root/setup.sh" "$root/deploy/provision.sh" "$root/deploy/bin" "$root/deploy/lib" >/dev/null; then
    fail "deploy must not enable or start opencode-serve"
fi
grep -q 'opencode-serve.service' "$root/deploy/lib/deploy-guard.sh" || fail "runtime units must install the serve unit"
grep -q 'lifedash_opencode_review_install' "$root/deploy/lib/local-agents.sh" || fail "ensure must install the reviewer"
grep -q 'lifedash-local-agents-ensure' "$root/setup.sh" || fail "setup.sh must install the agents"
grep -q 'lifedash-local-agents-ensure' "$root/deploy/provision.sh" || fail "provision must install the agents"
grep -q 'lifedash-local-agents-ensure' "$root/deploy/bin/lifedash-deploy" || fail "deploy must install the agents"

printf 'OPENCODE_SERVER_PASSWORD=\n' > "$tmp/empty.env"
lifedash_opencode_serve_password_ready "$tmp/empty.env" && fail "an empty password is not ready"
printf 'OPENCODE_SERVER_PASSWORD=from-password-manager\n' > "$tmp/ready.env"
lifedash_opencode_serve_password_ready "$tmp/ready.env" || fail "a password should be ready"
rm -f "$tmp/missing.env"
lifedash_opencode_serve_password_ready "$tmp/missing.env" && fail "a missing env file is not ready"

install_root=$tmp/root
mkdir -p "$install_root/etc/lifedash/opencode"
printf 'interactive-config-sentinel\n' > "$install_root/etc/lifedash/opencode.json"
printf 'dedicated-config-sentinel\n' > "$install_root/etc/lifedash/opencode/opencode.json"
printf 'OPENCODE_SERVER_PASSWORD=kept-secret\n' > "$install_root/etc/lifedash/opencode-serve.env"
marker=$tmp/systemctl-called
mkdir -p "$tmp/bin"
cat > "$tmp/bin/systemctl" <<'EOF'
#!/bin/sh
echo called >> "$SYSTEMCTL_MARK"
exit 99
EOF
chmod 755 "$tmp/bin/systemctl"
SYSTEMCTL_MARK=$marker PATH="$tmp/bin:$PATH" lifedash_opencode_review_install "$root" "$install_root"
# A second run repairs a drifted copy and still leaves the sentinel files alone.
printf 'drift\n' > "$install_root/etc/lifedash/opencode-review/opencode.json"
SYSTEMCTL_MARK=$marker PATH="$tmp/bin:$PATH" lifedash_opencode_review_install "$root" "$install_root"
[[ ! -e $marker ]] || fail "a prefixed install must not call systemctl"
[[ $(cat "$install_root/etc/lifedash/opencode.json") == interactive-config-sentinel ]] || fail "interactive opencode.json was overwritten"
[[ $(cat "$install_root/etc/lifedash/opencode/opencode.json") == dedicated-config-sentinel ]] || fail "dedicated opencode.json was overwritten"
grep -q 'kept-secret' "$install_root/etc/lifedash/opencode-serve.env" || fail "password file was overwritten"
cmp -s "$cfg" "$install_root/etc/lifedash/opencode-review/opencode.json" || fail "review config was not restored"
cmp -s "$root/deploy/opencode-review/agents/pr-reviewer.md" \
    "$install_root/etc/lifedash/opencode-review/agents/pr-reviewer.md" || fail "agent file mismatch"
cmp -s "$root/deploy/opencode-review/agents/pr-reviewer.prompt.md" \
    "$install_root/etc/lifedash/opencode-review/agents/pr-reviewer.prompt.md" || fail "prompt mismatch"
cmp -s "$preflight" "$install_root/usr/local/bin/lifedash-preflight" || fail "preflight binary mismatch"
cmp -s "$unit" "$install_root/etc/systemd/system/opencode-serve.service" || fail "unit mismatch"
[[ -f $install_root/etc/lifedash/opencode-serve.env.example ]] || fail "missing env example"
[[ $(stat -c %a "$install_root/etc/lifedash/opencode-review/opencode.json") == 640 ]] || fail "review config mode"
[[ $(stat -c %a "$install_root/usr/local/bin/lifedash-preflight") == 755 ]] || fail "preflight mode"
[[ $(stat -c %a "$install_root/var/lib/lifedash/preflight") == 750 ]] || fail "state dir mode"
[[ -d $install_root/var/lib/lifedash/preflight/runs ]] || fail "runs dir"
[[ -d $install_root/var/lib/lifedash/preflight/worktrees ]] || fail "worktrees dir"
if [[ $EUID -ne 0 ]]; then
    set +e
    lifedash_opencode_review_install "$root" >/dev/null 2>"$tmp/live.err"
    live_code=$?
    set -e
    [[ $live_code -eq 1 ]] || fail "live install without root should fail"
    grep -q 'run as root' "$tmp/live.err" || fail "live install should say it needs root"
fi

make_repo() {
    local dir=$1 file=$2 body=$3
    mkdir -p "$dir"
    git -C "$dir" init -q -b main
    git -C "$dir" config user.email test@example.com
    git -C "$dir" config user.name test
    git -C "$dir" config commit.gpgsign false
    printf '%s\n' "$body" > "$dir/$file"
    git -C "$dir" add "$file"
    git -C "$dir" commit -q -m base
    git -C "$dir" checkout -q -b change
}

run_preflight() {
    local repo=$1 state=$2
    shift 2
    PREFLIGHT_STATE_DIR=$state PREFLIGHT_LOCK_WAIT=5 \
        "$preflight" --repo "$repo" --base main --head HEAD "$@"
}

good=$tmp/good
good_state=$tmp/good-state
make_repo "$good" ok.sh '#!/bin/sh
set -eu
printf "ok\n"'
printf '%s\n' '#!/bin/sh
set -eu
printf "still ok\n"' > "$good/ok.sh"
git -C "$good" add ok.sh
git -C "$good" commit -q -m change
run_preflight "$good" "$good_state" --no-review --pr 29 --ci-run 501 --changes "one; two" >"$tmp/good.summary"
good_summary=$(cat "$tmp/good.summary")
[[ -f $good_summary ]] || fail "summary path was not printed"
good_dir=$(dirname "$good_summary")
jq -e '
  .schema == "preflight.run.v1"
  and .kind == "preflight"
  and .pr == 29
  and .ci_run_id == "501"
  and (.changes == ["one", "two"])
  and .checks.status == "green"
  and ([.checks.results[] | select(.name == "bash-syntax" and .status == "pass")] | length) == 1
  and .review.status == "skipped"
  and .review.verdict == null
  and .review.agent == "pr-reviewer"
  and .review.model == "ollama/lifedash-coder"
  and .review.cost_usd == 0
  and .review.tokens.input == 0
  and .review.tokens.output == 0
  and (.started_at | test("^[0-9]{4}-[0-9]{2}-[0-9]{2}T"))
  and (.finished_at | test("^[0-9]{4}-[0-9]{2}-[0-9]{2}T"))
  and (.head_sha | test("^[0-9a-f]{40}$"))
  and .artifacts.summary == .artifacts.dir + "/summary.md"
' "$good_dir/record.json" >/dev/null || fail "green record does not match preflight.run.v1"
grep -q 'Checks: green' "$good_summary" || fail "summary should report green checks"
grep -q 'First-pass review: skipped' "$good_summary" || fail "summary should report a skipped review"
[[ -L $good_state/latest-good ]] || fail "latest symlink"
[[ -z $(find "$good_state/worktrees" -mindepth 1 -print -quit) ]] || fail "worktree was left behind"
[[ ! -e $good_dir/opencode-events.jsonl ]] || fail "review events should not exist when review is skipped"

bad=$tmp/bad
bad_state=$tmp/bad-state
make_repo "$bad" bad.sh '#!/bin/sh
echo base
'
printf '%s\n' '#!/bin/sh
if
' > "$bad/bad.sh"
git -C "$bad" add bad.sh
git -C "$bad" commit -q -m change
set +e
run_preflight "$bad" "$bad_state" --pr 4 >"$tmp/bad.summary" 2>"$tmp/bad.err"
bad_code=$?
set -e
[[ $bad_code -eq 1 ]] || fail "a failed check should exit 1 (got $bad_code)"
bad_summary=$(cat "$tmp/bad.summary")
bad_dir=$(dirname "$bad_summary")
jq -e '
  .schema == "preflight.run.v1"
  and .checks.status == "failed"
  and ([.checks.results[] | select(.name == "bash-syntax" and .status == "fail")] | length) == 1
  and .review.status == "skipped"
' "$bad_dir/record.json" >/dev/null || fail "failed record should skip the review"
[[ ! -e $bad_dir/opencode-events.jsonl ]] || fail "a failed check must not call OpenCode"

echo ok
