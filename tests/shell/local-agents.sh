#!/usr/bin/env bash
# Hermes and OpenCode stay on loopback Ollama, with a 64k coding model.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
bash -n "$root/deploy/lib/local-agents.sh"
bash -n "$root/deploy/bin/lifedash-opencode"
bash -n "$root/deploy/bin/lifedash-local-agents-ensure"
bash -n "$root/deploy/bin/lifedash-deploy"
# shellcheck source=deploy/lib/local-agents.sh
source "$root/deploy/lib/local-agents.sh"
# shellcheck source=deploy/lib/ollama.sh
source "$root/deploy/lib/ollama.sh"

fail() { echo "FAIL: $*" >&2; exit 1; }

model=$(lifedash_agent_model)
base=$(lifedash_agent_base_model)
context=$(lifedash_agent_context)
[[ $model == lifedash-coder ]] || fail "coding model alias"
[[ $base == qwen2.5-coder:7b ]] || fail "base model"
[[ $context -ge 64000 ]] || fail "context must be at least 64k"

modelfile=$(lifedash_agent_modelfile)
printf '%s\n' "$modelfile" | grep -qx "FROM $base" || fail "modelfile must start from the base model"
printf '%s\n' "$modelfile" | grep -qx "PARAMETER num_ctx $context" || fail "modelfile must pin num_ctx"

large='{"chat_model": "qwen2.5:7b", "vram_mib": 8192}'
small='{"chat_model": "llama3.2:3b", "vram_mib": 4096}'
lifedash_agent_should_pull "$large" || fail "the 7B tier should pull"
lifedash_agent_should_pull "$small" && fail "a smaller plan must not pull"
lifedash_agent_should_pull '' && fail "an empty plan must not pull"

hermes=$(lifedash_hermes_config)
printf '%s\n' "$hermes" | grep -q 'provider: custom' || fail "hermes provider"
printf '%s\n' "$hermes" | grep -q 'base_url: http://127.0.0.1:11434/v1' || fail "hermes ollama url"
printf '%s\n' "$hermes" | grep -q "default: $model" || fail "hermes model"
printf '%s\n' "$hermes" | grep -q "context_length: $context" || fail "hermes context"
printf '%s\n' "$hermes" | grep -q "ollama_num_ctx: $context" || fail "hermes num_ctx"
printf '%s\n' "$hermes" | grep -q 'host: 127.0.0.1' || fail "gateway must bind loopback"
printf '%s\n' "$hermes" | grep -q '0.0.0.0' && fail "hermes config must not publish 0.0.0.0"
printf '%s\n' "$hermes" | grep -q 'OLLAMA_CONTEXT_LENGTH' && fail "do not set a server-wide context"

opencode=$(lifedash_opencode_config)
printf '%s\n' "$opencode" | python3 -m json.tool >/dev/null || fail "opencode config must be json"
printf '%s\n' "$opencode" | grep -q 'http://127.0.0.1:11434/v1' || fail "opencode ollama url"
printf '%s\n' "$opencode" | grep -q "\"$model\"" || fail "opencode model"
printf '%s\n' "$opencode" | grep -q "\"context\": $context" || fail "opencode context"
printf '%s\n' "$opencode" | grep -q "ollama/$model" || fail "opencode default model"
printf '%s\n' "$opencode" | grep -q '0.0.0.0' && fail "opencode config must not publish 0.0.0.0"
printf '%s\n' "$opencode" | grep -q '"hostname": "127.0.0.1"' || fail "opencode server stays on loopback"
printf '%s\n' "$opencode" | grep -qi 'opentunnel' && fail "opencode config must not use OpenTunnel"
printf '%s\n' "$opencode" | grep -qi 'cloudflare' && fail "opencode config must not use Cloudflare"

merge_src=$(mktemp)
cat > "$merge_src" <<'EOF'
{
  "model": "anthropic/claude-sonnet-4-5",
  "provider": {
    "anthropic": {
      "options": {"apiKey": "sk-ant-keep-this"}
    },
    "ollama": {
      "options": {"apiKey": "ollama-keep", "baseURL": "http://example.invalid/v1"}
    }
  }
}
EOF
merged=$(lifedash_opencode_merged "$merge_src")
printf '%s\n' "$merged" | python3 -m json.tool >/dev/null || fail "merged opencode config must be json"
printf '%s\n' "$merged" | grep -q 'sk-ant-keep-this' || fail "merge must keep a non-ollama provider key"
printf '%s\n' "$merged" | grep -q 'ollama-keep' || fail "merge must keep ollama auth"
printf '%s\n' "$merged" | grep -q 'http://127.0.0.1:11434/v1' || fail "merge must refresh the ollama url"
printf '%s\n' "$merged" | grep -q 'anthropic/claude-sonnet-4-5' || fail "merge must keep a non-ollama default model"
rm -f "$merge_src"

write_dir=$(mktemp -d)
cat > "$write_dir/opencode.json" <<'EOF'
{
  "model": "anthropic/claude-sonnet-4-5",
  "provider": { "anthropic": { "options": { "apiKey": "sk-ant-keep-this" } } }
}
EOF
lifedash_opencode_write "$write_dir/opencode.json"
[[ $(stat -c %a "$write_dir/opencode.json") == 640 ]] || fail "opencode.json must be mode 0640"
grep -q 'sk-ant-keep-this' "$write_dir/opencode.json" || fail "write must keep the other provider"
compgen -G "$write_dir/.opencode.*" >/dev/null && fail "temp file was left beside the config"
rm -rf "$write_dir"
# The pattern is a literal snippet of the installer, not a command to expand.
# shellcheck disable=SC2016
grep -F 'mktemp "$(dirname "$dest")/.opencode.XXXXXX"' "$root/deploy/lib/local-agents.sh" >/dev/null || fail "temp file must be created beside the config"
# The pattern is a literal snippet of the installer, not a command to expand.
# shellcheck disable=SC2016
grep -F 'chmod 0640 "$dest"' "$root/deploy/lib/local-agents.sh" >/dev/null || fail "opencode.json mode"
# shellcheck disable=SC2016
grep -F 'chmod 2750 "$dir"' "$root/deploy/lib/local-agents.sh" >/dev/null || fail "opencode config dir mode"
# shellcheck disable=SC2016
grep -F 'chown lifedash:lifedash "$dir" "$dest"' "$root/deploy/lib/local-agents.sh" >/dev/null || fail "opencode.json owner"
grep -F 'chown root:lifedash /etc/lifedash/opencode.json' "$root/deploy/lib/local-agents.sh" >/dev/null && fail "interactive config must not stay root-owned"
grep -F 'chown www-data' "$root/deploy/lib/local-agents.sh" >/dev/null && fail "www-data must not own the opencode config"
grep -F 'chmod 0644 /etc/lifedash/opencode.json' "$root/deploy/lib/local-agents.sh" >/dev/null && fail "opencode.json must not be world-readable"
grep -F 'chmod 0775 /etc/lifedash' "$root/deploy/lib/local-agents.sh" >/dev/null && fail "/etc/lifedash must not become group-writable"

openclaw=$(lifedash_openclaw_config)
printf '%s\n' "$openclaw" | python3 -m json.tool >/dev/null || fail "openclaw config must be json"
printf '%s\n' "$openclaw" | grep -q 'http://127.0.0.1:11434"' || fail "openclaw uses the native ollama url"
printf '%s\n' "$openclaw" | grep -q '/v1' && fail "openclaw must not use the OpenAI-compatible url"
printf '%s\n' "$openclaw" | grep -q "\"$model\"" || fail "openclaw model"
printf '%s\n' "$openclaw" | grep -q "ollama/$model" || fail "openclaw default model"
printf '%s\n' "$openclaw" | grep -q "\"contextTokens\": $context" || fail "openclaw context"
printf '%s\n' "$openclaw" | grep -q '"bind": "loopback"' || fail "openclaw gateway must be loopback"
printf '%s\n' "$openclaw" | grep -q '0.0.0.0' && fail "openclaw config must not publish 0.0.0.0"
printf '%s\n' "$openclaw" | grep -q 'install-daemon' && fail "openclaw config must not install a daemon"

key=$(openssl rand -hex 32)
envfile=$(mktemp)
printf 'API_SERVER_KEY=%s\n' "$key" > "$envfile"
got=$(lifedash_hermes_existing_key "$envfile") || fail "existing key should be kept"
[[ $got == "$key" ]] || fail "key round trip"
lifedash_hermes_existing_key /no/such/hermes.env && fail "a missing env file has no key"
printf 'API_SERVER_KEY=short\n' > "$envfile"
lifedash_hermes_existing_key "$envfile" && fail "a short key is rejected"
rm -f "$envfile"
lifedash_hermes_key_ok "$key" || fail "generated key shape"
lifedash_hermes_env "$key" | grep -q "API_SERVER_KEY=$key" || fail "env must carry the key"
lifedash_hermes_env "$key" | grep -q 'API_SERVER_HOST=127.0.0.1' || fail "env host"
lifedash_hermes_env 'nope' && fail "env must reject a bad key"

dropin=$(lifedash_ollama_dropin)
printf '%s\n' "$dropin" | grep -q 'OLLAMA_HOST=127.0.0.1:11434' || fail "ollama drop-in stays on loopback"
printf '%s\n' "$dropin" | grep -q 'OLLAMA_CONTEXT_LENGTH' && fail "ollama drop-in must not set a global context"

unit=$root/deploy/systemd/lifedash-hermes-gateway.service
grep -q 'API_SERVER_HOST=127.0.0.1' "$unit" || fail "gateway unit must bind loopback"
grep -q '0.0.0.0' "$unit" && fail "gateway unit must not publish 0.0.0.0"
grep -q 'User=lifedash' "$unit" || fail "gateway runs as lifedash"

grep -q 'lifedash-local-agents-ensure' "$root/setup.sh" || fail "setup.sh must install the agents"
grep -q 'lifedash-local-agents-ensure' "$root/deploy/provision.sh" || fail "provision must install the agents"
grep -q 'lifedash-local-agents-ensure' "$root/deploy/bin/lifedash-deploy" || fail "deploy must install the agents"
grep -q 'lifedash-ollama-ensure' "$root/setup.sh" || fail "setup.sh must still install ollama"

pool=$root/deploy/php/lifedash-pool.conf
if grep -q '^php_admin_value\[open_basedir\]' "$pool"; then
    fail "the pool must not set open_basedir"
fi
grep -q 'admin filesystem allowlist' "$pool" || fail "the pool must say why open_basedir is unset"
grep -q 'install-cli.sh' "$root/deploy/lib/local-agents.sh" || fail "ensure must install openclaw"
grep -q -- '--no-onboard' "$root/deploy/lib/local-agents.sh" || fail "openclaw install skips onboarding"
if grep -E '(^|[[:space:]])--onboard([[:space:]]|$)' "$root/deploy/lib/local-agents.sh"; then
    fail "do not pass --onboard"
fi
grep -q 'install-daemon' "$root/deploy/lib/local-agents.sh" && fail "do not install the openclaw daemon"
[[ -f $root/deploy/bin/lifedash-openclaw ]] || fail "missing openclaw wrapper"
grep -q 'OPENCLAW_HOME=/var/lib/lifedash/openclaw' "$root/deploy/bin/lifedash-openclaw" || fail "wrapper pins the openclaw home"

page=$root/templates/hermes.php
grep -q 'lifedash-coder' "$page" || fail "the chat page names the model"
grep -q '65536' "$page" || fail "the chat page names the context"
for tunnel in "$root/deploy/bin/lifedash-cloudflared" "$root/deploy/systemd/cloudflared.service" "$root/deploy/cloudflared/config.yml.template"; do
    [[ -f "$tunnel" ]] || fail "missing $tunnel"
    if grep -q '8642' "$tunnel"; then
        fail "the tunnel must not mention the Hermes port"
    fi
    if grep -q '4096' "$tunnel"; then
        fail "the tunnel must not mention the OpenCode serve port"
    fi
done

unit=$root/deploy/systemd/opencode-serve.service
grep -q '^ProtectSystem=strict$' "$unit" || fail "serve unit must keep ProtectSystem=strict"
grep -q '^Environment=OPENCODE_CONFIG=/etc/lifedash/opencode/opencode.json$' "$unit" || fail "serve unit must read the dedicated config"
grep -F 'Environment=OPENCODE_CONFIG=/etc/lifedash/opencode.json' "$unit" >/dev/null && fail "serve unit must not keep the legacy config path"
grep -q 'test ! -L /etc/lifedash/opencode/opencode.json' "$unit" || fail "serve unit must refuse a symlink config"
grep -q 'OPENCODE_CONFIG:-/etc/lifedash/opencode/opencode.json' "$root/deploy/bin/lifedash-opencode" || fail "wrapper must default to the dedicated config"
grep -q '^ProtectHome=yes$' "$unit" || fail "serve unit must keep ProtectHome=yes"
grep -q '^ReadWritePaths=/var/lib/lifedash/opencode -/srv/dev -/var/lib/lifedash/repos$' "$unit" || fail "serve unit must write the repo allowlist"
grep -q '^WorkingDirectory=-/srv/dev/sandbox$' "$unit" || fail "serve unit working directory is not the sandbox"
grep -q '^Environment=HOME=/var/lib/lifedash/opencode$' "$unit" || fail "serve unit must keep the opencode home"
grep -q 'WorkingDirectory=/var/lib/lifedash/opencode' "$unit" && fail "serve unit still uses the opencode home as its working directory"
perms_before_ensure() {
    local file=$1
    local perms ensure
    perms=$(grep -m 1 -n 'deploy/bin/lifedash-perms' "$file" | cut -d: -f1)
    ensure=$(grep -m 1 -n 'lifedash-local-agents-ensure' "$file" | cut -d: -f1)
    [[ -n $perms && -n $ensure && $perms -lt $ensure ]] || fail "$file restarts opencode before the sandbox exists"
}
perms_before_ensure "$root/deploy/bin/lifedash-deploy"
perms_before_ensure "$root/deploy/provision.sh"
grep -q 'lifedash_install_runtime_units' "$root/deploy/bin/lifedash-deploy" || fail "deploy must install the serve unit"
grep -q 'lifedash-local-agents-ensure' "$root/deploy/bin/lifedash-deploy" || fail "deploy must refresh a running serve"
grep -q 'lifedash-local-agents-ensure' "$root/deploy/provision.sh" || fail "provision must install the serve unit"
grep -q 'daemon-reload' "$root/deploy/lib/local-agents.sh" || fail "a changed serve unit must reload systemd"
grep -q 'try-restart opencode-serve.service' "$root/deploy/lib/local-agents.sh" || fail "a changed unit must try-restart a running serve"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

# Migration: copy a regular legacy file once, leave /etc/lifedash unwritable
# by the group, and leave the reviewer file untouched.
migrate=$tmp/migrate
mkdir -p "$migrate/etc/lifedash/opencode-review"
chmod 751 "$migrate/etc/lifedash"
printf 'review-sentinel\n' > "$migrate/etc/lifedash/opencode-review/opencode.json"
chmod 0640 "$migrate/etc/lifedash/opencode-review/opencode.json"
printf 'root-sibling\n' > "$migrate/etc/lifedash/provision.conf"
chmod 600 "$migrate/etc/lifedash/provision.conf"
cat > "$migrate/etc/lifedash/opencode.json" <<'EOF'
{
  "model": "anthropic/claude-sonnet-4-5",
  "provider": { "anthropic": { "options": { "apiKey": "sk-ant-keep-this" } } }
}
EOF
lifedash_opencode_config_install "$migrate"
[[ $(stat -c %a "$migrate/etc/lifedash") == 751 ]] || fail "migration must not loosen /etc/lifedash"
[[ $(stat -c %a "$migrate/etc/lifedash/provision.conf") == 600 ]] || fail "sibling config mode changed"
[[ $(cat "$migrate/etc/lifedash/provision.conf") == root-sibling ]] || fail "sibling config was rewritten"
[[ $(stat -c %a "$migrate/etc/lifedash/opencode") == 2750 ]] || fail "dedicated dir must be mode 2750"
[[ $(stat -c %a "$migrate/etc/lifedash/opencode/opencode.json") == 640 ]] || fail "dedicated config must be mode 0640"
grep -q 'sk-ant-keep-this' "$migrate/etc/lifedash/opencode/opencode.json" || fail "migration must keep the legacy provider"
grep -q 'http://127.0.0.1:11434/v1' "$migrate/etc/lifedash/opencode/opencode.json" || fail "migration must merge the ollama url"
[[ $(cat "$migrate/etc/lifedash/opencode-review/opencode.json") == review-sentinel ]] || fail "review config was rewritten"
[[ $(stat -c %a "$migrate/etc/lifedash/opencode-review/opencode.json") == 640 ]] || fail "review config mode changed"
printf '%s\n' '{"provider":{"anthropic":{"options":{"apiKey":"sk-ant-should-not-replace"}}}}' > "$migrate/etc/lifedash/opencode.json"
chmod 755 "$migrate/etc/lifedash/opencode"
lifedash_opencode_config_install "$migrate"
grep -q 'sk-ant-keep-this' "$migrate/etc/lifedash/opencode/opencode.json" || fail "an existing dedicated config must not be replaced from the legacy file"
grep -q 'sk-ant-should-not-replace' "$migrate/etc/lifedash/opencode/opencode.json" && fail "legacy file must not clobber the dedicated config"
[[ $(stat -c %a "$migrate/etc/lifedash/opencode") == 2750 ]] || fail "a second install must restore mode 2750"
[[ $(stat -c %a "$migrate/etc/lifedash") == 751 ]] || fail "a second install must still leave /etc/lifedash alone"
[[ $(cat "$migrate/etc/lifedash/opencode-review/opencode.json") == review-sentinel ]] || fail "review config changed on the second install"

fresh=$tmp/fresh
mkdir -p "$fresh/etc/lifedash"
chmod 751 "$fresh/etc/lifedash"
lifedash_opencode_config_install "$fresh"
[[ -f $fresh/etc/lifedash/opencode/opencode.json ]] || fail "a fresh install must create the dedicated config"
[[ $(stat -c %a "$fresh/etc/lifedash") == 751 ]] || fail "a fresh install must not loosen /etc/lifedash"
[[ $(stat -c %a "$fresh/etc/lifedash/opencode") == 2750 ]] || fail "a fresh dedicated dir must be mode 2750"
[[ $(stat -c %a "$fresh/etc/lifedash/opencode/opencode.json") == 640 ]] || fail "a fresh dedicated config must be mode 0640"
grep -q '"hostname": "127.0.0.1"' "$fresh/etc/lifedash/opencode/opencode.json" || fail "a fresh config must stay on loopback"

refuse_symlink() {
    local base=$1
    if lifedash_opencode_config_place "$base"; then
        fail "symlink layout under $base must be refused"
    fi
}
link_dir=$tmp/link-dir
mkdir -p "$link_dir/etc/lifedash" "$link_dir/outside"
printf 'outside-keep\n' > "$link_dir/outside/opencode.json"
ln -s "$link_dir/outside" "$link_dir/etc/lifedash/opencode"
printf '%s\n' '{"model":"legacy"}' > "$link_dir/etc/lifedash/opencode.json"
refuse_symlink "$link_dir"
[[ $(cat "$link_dir/outside/opencode.json") == outside-keep ]] || fail "a directory symlink was followed"

link_src=$tmp/link-src
mkdir -p "$link_src/etc/lifedash" "$link_src/secret"
printf '%s\n' '{"apiKey":"from-link"}' > "$link_src/secret/opencode.json"
ln -s "$link_src/secret/opencode.json" "$link_src/etc/lifedash/opencode.json"
refuse_symlink "$link_src"
[[ ! -e $link_src/etc/lifedash/opencode/opencode.json ]] || fail "a legacy symlink was copied"

link_dest=$tmp/link-dest
mkdir -p "$link_dest/etc/lifedash/opencode" "$link_dest/secret"
printf 'keep-dest\n' > "$link_dest/secret/opencode.json"
ln -s "$link_dest/secret/opencode.json" "$link_dest/etc/lifedash/opencode/opencode.json"
printf '%s\n' '{"model":"legacy"}' > "$link_dest/etc/lifedash/opencode.json"
refuse_symlink "$link_dest"
[[ $(cat "$link_dest/secret/opencode.json") == keep-dest ]] || fail "a destination symlink was replaced"
if lifedash_opencode_config_install "$link_dest"; then
    fail "install must refuse a destination symlink"
fi
[[ $(cat "$link_dest/secret/opencode.json") == keep-dest ]] || fail "install followed a destination symlink"

link_parent=$tmp/link-parent
mkdir -p "$link_parent/etc" "$link_parent/real"
printf 'kept-parent\n' > "$link_parent/real/marker"
ln -s "$link_parent/real" "$link_parent/etc/lifedash"
refuse_symlink "$link_parent"
[[ ! -e $link_parent/real/opencode/opencode.json ]] || fail "a parent symlink was followed"
[[ $(cat "$link_parent/real/marker") == kept-parent ]] || fail "parent symlink target changed"

write_link=$tmp/write-link
mkdir -p "$write_link"
printf 'keep-write\n' > "$write_link/target.json"
ln -s "$write_link/target.json" "$write_link/opencode.json"
if lifedash_opencode_write "$write_link/opencode.json"; then
    fail "write must refuse a symlink dest"
fi
[[ $(cat "$write_link/target.json") == keep-write ]] || fail "write followed a symlink dest"
mkdir -p "$write_link/real"
printf '%s\n' '{"model":"x"}' > "$write_link/real/opencode.json"
ln -s "$write_link/real" "$write_link/linked-parent"
if lifedash_opencode_write "$write_link/linked-parent/opencode.json"; then
    fail "write must refuse a symlink parent"
fi
[[ $(cat "$write_link/real/opencode.json") == '{"model":"x"}' ]] || fail "write followed a symlink parent"
grep -q 'try-restart opencode-serve.service' "$root/deploy/lib/local-agents.sh" || fail "a changed unit must try-restart a running serve"
grep -q 'lifedash_opencode_ufw_ensure' "$root/deploy/lib/local-agents.sh" || fail "ensure must open 4096 when UFW is active"
lifedash_opencode_cidr_wildcard '0.0.0.0/0' || fail "0.0.0.0/0 is a wildcard"
lifedash_opencode_cidr_wildcard '::/0' || fail "::/0 is a wildcard"
lifedash_opencode_cidr_wildcard '10.1.0.0/24' && fail "a LAN CIDR is not a wildcard"
lifedash_opencode_lan_cidr_ok '10.1.0.0/24' || fail "a LAN CIDR should be accepted"
lifedash_opencode_lan_cidr_ok '0.0.0.0/0' && fail "a /0 network is not a LAN"

mkdir -p "$tmp/bin"
cat > "$tmp/bin/systemctl" <<'EOF'
#!/bin/sh
printf '%s\n' "$*" >> "$SYSTEMCTL_LOG"
if [ "$1" = is-active ]; then
    exit "${SYSTEMCTL_ACTIVE:-0}"
fi
if [ "$1" = try-restart ]; then
    exit "${SYSTEMCTL_RESTART:-0}"
fi
exit 0
EOF
chmod 755 "$tmp/bin/systemctl"
restart_log=$tmp/restart.log
: > "$restart_log"
SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=0 OPENCODE_SERVE_RESTART_STAMP=$tmp/absent-stamp PATH="$tmp/bin:$PATH" \
    lifedash_opencode_serve_refresh 1 >"$tmp/restart.out"
grep -q 'try-restart opencode-serve.service' "$restart_log" || fail "an active changed unit must try-restart"
grep -q 'restarted on 0.0.0.0:4096' "$tmp/restart.out" || fail "restart log must name the LAN bind"
: > "$restart_log"
SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=0 OPENCODE_SERVE_RESTART_STAMP=$tmp/absent-stamp PATH="$tmp/bin:$PATH" \
    lifedash_opencode_serve_refresh 0 >"$tmp/unchanged.out"
grep -q 'try-restart' "$restart_log" && fail "an unchanged unit must stay running"
grep -q 'left running on 0.0.0.0:4096' "$tmp/unchanged.out" || fail "an unchanged unit should say it was left running"
: > "$restart_log"
SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=3 OPENCODE_SERVE_RESTART_STAMP=$tmp/absent-stamp PATH="$tmp/bin:$PATH" \
    lifedash_opencode_serve_refresh 1 >"$tmp/stopped.out"
grep -q 'try-restart' "$restart_log" && fail "a stopped unit must not be started"
grep -q 'left stopped' "$tmp/stopped.out" || fail "a stopped unit should stay stopped"

cat > "$tmp/bin/ufw" <<'EOF'
#!/bin/sh
printf '%s\n' "$*" >> "$UFW_LOG"
exit 0
EOF
chmod 755 "$tmp/bin/ufw"
printf 'LAN_CIDR=%s\nALLOW_CIDRS=%s\n' '10.1.0.0/24' '0.0.0.0/0' > "$tmp/provision.conf"
cat > "$tmp/ufw-status" <<'EOF'
Status: active

To                         Action      From
--                         ------      ----
22/tcp                     ALLOW       10.1.0.0/24
80/tcp                     ALLOW       10.1.0.0/24
443/tcp                    ALLOW       10.1.0.0/24
EOF
ufw_log=$tmp/ufw.log
: > "$ufw_log"
UFW_LOG=$ufw_log OPENCODE_UFW_CONF=$tmp/provision.conf OPENCODE_UFW_STATUS_FILE=$tmp/ufw-status \
    PATH="$tmp/bin:$PATH" lifedash_opencode_ufw_ensure >"$tmp/ufw.out" 2>"$tmp/ufw.err"
grep -q 'allow from 10.1.0.0/24 to any port 4096 proto tcp' "$ufw_log" || fail "active UFW should allow 4096 from the LAN CIDR"
grep -q 'refusing UFW allow for 4096 from 0.0.0.0/0' "$tmp/ufw.err" || fail "a wildcard source must be refused"
grep -q '0.0.0.0/0' "$ufw_log" && fail "ufw must not be asked to allow a wildcard"
: > "$ufw_log"
printf 'Status: active\n\n22/tcp ALLOW 10.2.0.0/24\n' > "$tmp/ufw-from-rules"
UFW_LOG=$ufw_log OPENCODE_UFW_CONF=$tmp/missing.conf OPENCODE_UFW_STATUS_FILE=$tmp/ufw-from-rules \
    PATH="$tmp/bin:$PATH" lifedash_opencode_ufw_ensure >"$tmp/ufw-rules.out" 2>"$tmp/ufw-rules.err"
grep -q 'allow from 10.2.0.0/24 to any port 4096 proto tcp' "$ufw_log" || fail "4096 should follow an existing LAN allow"
: > "$ufw_log"
printf 'Status: active\n' > "$tmp/ufw-empty"
UFW_LOG=$ufw_log OPENCODE_UFW_CONF=$tmp/missing.conf OPENCODE_UFW_STATUS_FILE=$tmp/ufw-empty \
    PATH="$tmp/bin:$PATH" lifedash_opencode_ufw_ensure >"$tmp/ufw-empty.out" 2>"$tmp/ufw-empty.err"
[[ ! -s $ufw_log ]] || fail "UFW with no LAN CIDR must not be changed"
grep -q 'port 4096 has no LAN allow' "$tmp/ufw-empty.err" || fail "UFW with no LAN CIDR must warn"
: > "$ufw_log"
printf 'Status: inactive\n' > "$tmp/ufw-off"
UFW_LOG=$ufw_log OPENCODE_UFW_CONF=$tmp/provision.conf OPENCODE_UFW_STATUS_FILE=$tmp/ufw-off \
    PATH="$tmp/bin:$PATH" lifedash_opencode_ufw_ensure >"$tmp/ufw-off.out" 2>"$tmp/ufw-off.err"
[[ ! -s $ufw_log ]] || fail "inactive UFW must be left alone"
grep -q 'no LAN allow' "$tmp/ufw-off.err" && fail "inactive UFW must not warn"

# printf %q stores two CIDRs as backslash-space. Both must be allowed.
printf 'ALLOW_CIDRS=%s\n' '100.64.0.0/10\ 10.8.0.0/24' > "$tmp/two.conf"
mapfile -t cidrs < <(lifedash_opencode_conf_cidrs "$tmp/two.conf")
[[ ${#cidrs[@]} -eq 2 ]] || fail "escaped ALLOW_CIDRS must split into two CIDRs"
[[ ${cidrs[0]} == '100.64.0.0/10' && ${cidrs[1]} == '10.8.0.0/24' ]] || fail "escaped ALLOW_CIDRS parsed the wrong ranges"
: > "$ufw_log"
printf 'Status: active\n' > "$tmp/ufw-two"
UFW_LOG=$ufw_log OPENCODE_UFW_CONF=$tmp/two.conf OPENCODE_UFW_STATUS_FILE=$tmp/ufw-two \
    PATH="$tmp/bin:$PATH" lifedash_opencode_ufw_ensure >"$tmp/ufw-two.out" 2>"$tmp/ufw-two.err"
grep -q 'allow from 100.64.0.0/10 to any port 4096 proto tcp' "$ufw_log" || fail "the first escaped CIDR must be allowed"
grep -q 'allow from 10.8.0.0/24 to any port 4096 proto tcp' "$ufw_log" || fail "the second escaped CIDR must be allowed"

# Deploy copies the unit in lifedash_install_runtime_units, then ensure
# compares again. An active serve must still reload and try-restart.
# shellcheck source=deploy/lib/deploy-guard.sh
source "$root/deploy/lib/deploy-guard.sh"
prefix=$tmp/unit-root
mkdir -p "$prefix/etc/systemd/system"
printf '%s\n' '[Service]' 'ExecStart=/usr/bin/opencode serve --hostname 127.0.0.1 --port 4096' \
    > "$prefix/etc/systemd/system/opencode-serve.service"
stamp=$tmp/unit-changed
: > "$restart_log"
SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=0 \
    LIFEDASH_UNIT_ROOT=$prefix OPENCODE_SERVE_RESTART_STAMP=$stamp \
    PATH="$tmp/bin:$PATH" \
    lifedash_install_runtime_units "$root" lifedash
for timer in "$root"/deploy/systemd/lifedash-job-*.timer; do
    [[ -f $prefix/etc/systemd/system/${timer##*/} ]] || fail "deploy must install ${timer##*/}"
done
[[ -f $stamp ]] || fail "a unit that differed before the copy must be marked"
grep -q -- '--hostname 0.0.0.0' "$prefix/etc/systemd/system/opencode-serve.service" || fail "the copied unit must listen on the LAN"
: > "$restart_log"
printf '%s\n' 'opencode serve --hostname 127.0.0.1 --port 4096' > "$tmp/cmdline"
SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=0 \
    OPENCODE_SERVE_RESTART_STAMP=$stamp OPENCODE_SERVE_CMDLINE_FILE=$tmp/cmdline \
    OPENCODE_SERVE_FORCE_REFRESH=1 PATH="$tmp/bin:$PATH" \
    lifedash_opencode_review_install "$root" "$prefix" >"$tmp/after-copy.out"
grep -q 'daemon-reload' "$restart_log" || fail "review install must reload after the earlier copy"
grep -q 'try-restart opencode-serve.service' "$restart_log" || fail "an active serve must restart after the unit was copied earlier"
grep -q 'restarted on 0.0.0.0:4096' "$tmp/after-copy.out" || fail "the log must say the LAN listener was restarted"
[[ ! -e $stamp ]] || fail "the restart mark must be cleared"
unset OPENCODE_SERVE_FORCE_REFRESH

: > "$restart_log"
SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=0 \
    OPENCODE_SERVE_RESTART_STAMP=$tmp/absent-stamp OPENCODE_SERVE_CMDLINE_FILE=$tmp/cmdline \
    PATH="$tmp/bin:$PATH" \
    lifedash_opencode_serve_refresh 0 >"$tmp/cmdline-restart.out"
grep -q 'try-restart opencode-serve.service' "$restart_log" || fail "a process still on 127.0.0.1 must restart"

cat > "$tmp/bin/systemctl" <<'EOF'
#!/bin/sh
printf '%s\n' "$*" >> "$SYSTEMCTL_LOG"
if [ "$1" = is-active ]; then
    exit "${SYSTEMCTL_ACTIVE:-0}"
fi
if [ "$1" = show ]; then
    case "$3" in
        NeedDaemonReload) printf '%s\n' "${SYSTEMCTL_NEED_RELOAD:-no}" ;;
    esac
    exit 0
fi
if [ "$1" = try-restart ]; then
    exit "${SYSTEMCTL_RESTART:-0}"
fi
exit 0
EOF
chmod 755 "$tmp/bin/systemctl"
printf '%s\n' 'opencode serve --hostname 0.0.0.0 --port 4096' > "$tmp/cmdline"
: > "$restart_log"
SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=0 SYSTEMCTL_NEED_RELOAD=yes \
    OPENCODE_SERVE_RESTART_STAMP=$tmp/absent-stamp OPENCODE_SERVE_CMDLINE_FILE=$tmp/cmdline \
    PATH="$tmp/bin:$PATH" \
    lifedash_opencode_serve_refresh 0 >"$tmp/reload-restart.out"
grep -q 'daemon-reload' "$restart_log" || fail "NeedDaemonReload must still reload"
grep -q 'try-restart opencode-serve.service' "$restart_log" || fail "NeedDaemonReload must restart a running serve"
: > "$restart_log"
SYSTEMCTL_NEED_RELOAD=no \
    SYSTEMCTL_LOG=$restart_log SYSTEMCTL_ACTIVE=0 \
    OPENCODE_SERVE_RESTART_STAMP=$tmp/absent-stamp OPENCODE_SERVE_CMDLINE_FILE=$tmp/cmdline \
    PATH="$tmp/bin:$PATH" \
    lifedash_opencode_serve_refresh 0 >"$tmp/already.out"
grep -q 'try-restart' "$restart_log" && fail "a serve already on 0.0.0.0 must stay running"
grep -q 'left running on 0.0.0.0:4096' "$tmp/already.out" || fail "an already-bound serve should say it was left running"

echo ok
