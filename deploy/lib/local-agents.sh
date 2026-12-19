# Hermes Agent, OpenCode, and OpenClaw on the existing loopback Ollama. Sourced, not executed.
# shellcheck shell=bash
#
# Model: qwen2.5-coder:7b, published as lifedash-coder with num_ctx 65536.
# Qwen2.5-Coder is tool-capable and its native window is 128k, so 64k fits.
# The Ollama default tag is about 4.7 GiB of Q4 weights. A 64k cache for this
# 7B is about 4 GiB more. 12 GiB of VRAM keeps both on the GPU. 8 GiB of VRAM,
# or 16 GiB of RAM with no GPU, is the same bar this host already uses for
# qwen2.5:7b; the 64k cache then spills some layers into system RAM.
# gemma4:31b and qwen2.5-coder:32b need about 24 GiB for the weights and
# closer to 40 GiB to hold a 64k dense cache on the GPU, so they are not
# the default here.
#
# Context is pinned on lifedash-coder only. Do not set OLLAMA_CONTEXT_LENGTH
# on the Ollama service: that would also enlarge the dashboard chat and
# embedding models. Hermes sends ollama_num_ctx as well; OpenCode uses the
# OpenAI-compatible endpoint, which honors the Modelfile num_ctx.

lifedash_agent_base_model() { printf '%s\n' 'qwen2.5-coder:7b'; }
lifedash_agent_model() { printf '%s\n' 'lifedash-coder'; }
lifedash_agent_context() { printf '%s\n' '65536'; }

lifedash_agent_modelfile() {
    printf 'FROM %s\nPARAMETER num_ctx %s\n' "$(lifedash_agent_base_model)" "$(lifedash_agent_context)"
}

# Pull only when the dashboard hardware plan already chose its large chat
# model (8 GiB VRAM, or 16 GiB RAM on CPU). A smaller box keeps the config
# and skips the download.
lifedash_agent_should_pull() {
    local plan=$1
    [[ $plan == *'"chat_model": "qwen2.5:7b"'* || $plan == *'"chat_model":"qwen2.5:7b"'* ]]
}

lifedash_hermes_config() {
    cat <<EOF
# lifedash-managed-model
# Rewritten by lifedash-local-agents-ensure. The API key stays in .env.
model:
  default: $(lifedash_agent_model)
  provider: custom
  base_url: http://127.0.0.1:11434/v1
  context_length: $(lifedash_agent_context)
  ollama_num_ctx: $(lifedash_agent_context)
gateway:
  api_server:
    enabled: true
    host: 127.0.0.1
    port: 8642
EOF
}

lifedash_hermes_key_ok() {
    [[ $1 =~ ^[A-Za-z0-9]{32,128}$ ]]
}

# Print an existing API_SERVER_KEY, or fail when the file has none.
lifedash_hermes_existing_key() {
    local file=$1 line key
    [[ -f $file ]] || return 1
    while IFS= read -r line || [[ -n $line ]]; do
        case $line in
            API_SERVER_KEY=*)
                key=${line#API_SERVER_KEY=}
                lifedash_hermes_key_ok "$key" || return 1
                printf '%s\n' "$key"
                return 0
                ;;
        esac
    done < "$file"
    return 1
}

lifedash_hermes_env() {
    local key=$1
    lifedash_hermes_key_ok "$key" || return 1
    printf 'API_SERVER_ENABLED=true\nAPI_SERVER_HOST=127.0.0.1\nAPI_SERVER_PORT=8642\nAPI_SERVER_KEY=%s\n' "$key"
}

lifedash_opencode_config() {
    local model context
    model=$(lifedash_agent_model)
    context=$(lifedash_agent_context)
    cat <<EOF
{
  "\$schema": "https://opencode.ai/config.json",
  "server": {
    "hostname": "127.0.0.1",
    "port": 4096
  },
  "provider": {
    "ollama": {
      "npm": "@ai-sdk/openai-compatible",
      "name": "Ollama",
      "options": {
        "baseURL": "http://127.0.0.1:11434/v1"
      },
      "models": {
        "$model": {
          "name": "Life-Dashboard coder",
          "limit": {
            "context": $context,
            "output": 8192
          }
        }
      }
    }
  },
  "model": "ollama/$model"
}
EOF
}

# Refresh the Ollama block and leave every other provider, including its auth, in place.
# A default model that is not ollama/ is kept.
lifedash_opencode_merged() {
    local dest=$1 fresh
    fresh=$(lifedash_opencode_config)
    python3 - "$dest" "$fresh" <<'PY'
import json, sys
dest, fresh_raw = sys.argv[1], sys.argv[2]
fresh = json.loads(fresh_raw)
try:
    with open(dest, encoding="utf-8") as handle:
        loaded = json.load(handle)
except FileNotFoundError:
    loaded = {}
except (OSError, json.JSONDecodeError):
    sys.exit(1)
if not isinstance(loaded, dict):
    sys.exit(1)
providers = loaded.get("provider")
if not isinstance(providers, dict):
    providers = {}
fresh_providers = fresh.get("provider") if isinstance(fresh.get("provider"), dict) else {}
fresh_ollama = fresh_providers.get("ollama") if isinstance(fresh_providers.get("ollama"), dict) else {}
old = providers.get("ollama")
if isinstance(old, dict):
    merged = dict(old)
    for key, value in fresh_ollama.items():
        if key not in ("options", "models"):
            merged[key] = value
    old_opts = old.get("options") if isinstance(old.get("options"), dict) else {}
    new_opts = dict(old_opts)
    fresh_opts = fresh_ollama.get("options") if isinstance(fresh_ollama.get("options"), dict) else {}
    new_opts.update(fresh_opts)
    merged["options"] = new_opts
    old_models = old.get("models") if isinstance(old.get("models"), dict) else {}
    new_models = dict(old_models)
    fresh_models = fresh_ollama.get("models") if isinstance(fresh_ollama.get("models"), dict) else {}
    new_models.update(fresh_models)
    merged["models"] = new_models
    providers["ollama"] = merged
else:
    providers["ollama"] = fresh_ollama
loaded["provider"] = providers
model = loaded.get("model")
if not isinstance(model, str) or model == "" or model.startswith("ollama/"):
    loaded["model"] = fresh.get("model")
server = loaded.get("server")
if not isinstance(server, dict):
    server = {}
fresh_server = fresh.get("server") if isinstance(fresh.get("server"), dict) else {}
server["hostname"] = fresh_server.get("hostname", "127.0.0.1")
server["port"] = fresh_server.get("port", 4096)
loaded["server"] = server
if "$schema" not in loaded and "$schema" in fresh:
    loaded["$schema"] = fresh["$schema"]
json.dump(loaded, sys.stdout, indent=2)
sys.stdout.write("\n")
PY
}

# A symlink would let the rename land outside the dedicated directory.
lifedash_opencode_refuse_symlink() {
    local path=$1
    if [[ -L $path ]]; then
        echo "opencode: refusing symlink $path" >&2
        return 1
    fi
}

# Write a new file as-is. An existing file is merged so other providers stay.
lifedash_opencode_write() {
    local dest=$1 tmp parent
    parent=$(dirname "$dest")
    lifedash_opencode_refuse_symlink "$dest" || return 1
    lifedash_opencode_refuse_symlink "$parent" || return 1
    if [[ -e $dest && ! -f $dest ]]; then
        echo "opencode: $dest is not a regular file" >&2
        return 1
    fi
    if [[ ! -e $dest ]]; then
        lifedash_opencode_config > "$dest"
        chmod 0640 "$dest"
        return 0
    fi
    if ! command -v python3 >/dev/null 2>&1; then
        echo "opencode: python3 is missing, so $dest was left in place" >&2
        return 0
    fi
    # Same directory so the rename stays on one filesystem.
    tmp=$(mktemp "$(dirname "$dest")/.opencode.XXXXXX")
    if ! lifedash_opencode_merged "$dest" > "$tmp"; then
        rm -f "$tmp"
        echo "opencode: could not merge providers, so $dest was left in place" >&2
        return 0
    fi
    mv "$tmp" "$dest"
    chmod 0640 "$dest"
}

# Interactive config directory. PHP-FPM and opencode-serve both run as lifedash,
# so this directory is lifedash:lifedash. /etc/lifedash stays root-owned.
# A regular legacy file is copied once and an existing dest is never replaced by that copy.
# opencode-review is not touched.
lifedash_opencode_config_place() {
    local prefix=${1:-}
    local etc="${prefix}/etc/lifedash"
    local dir="${etc}/opencode"
    local legacy="${etc}/opencode.json"
    local dest="${dir}/opencode.json"
    local live=0
    [[ -z $prefix ]] && live=1

    lifedash_opencode_refuse_symlink "$etc" || return 1
    lifedash_opencode_refuse_symlink "$dir" || return 1
    lifedash_opencode_refuse_symlink "$legacy" || return 1
    lifedash_opencode_refuse_symlink "$dest" || return 1
    if [[ -e $etc && ! -d $etc ]]; then
        echo "opencode: $etc is not a directory" >&2
        return 1
    fi
    if [[ ! -d $etc ]]; then
        install -d -m 0755 "$etc"
    fi
    if [[ -e $dir && ! -d $dir ]]; then
        echo "opencode: $dir is not a directory" >&2
        return 1
    fi
    install -d -m 2750 "$dir"
    # install -d does not leave an existing directory at 2750 until chmod.
    chmod 2750 "$dir"
    if [[ $live -eq 1 ]]; then
        chown lifedash:lifedash "$dir"
    fi
    if [[ -e $dest ]]; then
        if [[ ! -f $dest ]]; then
            echo "opencode: $dest is not a regular file" >&2
            return 1
        fi
        return 0
    fi
    if [[ -f $legacy ]]; then
        cp -- "$legacy" "$dest"
        chmod 0640 "$dest"
        if [[ $live -eq 1 ]]; then
            chown lifedash:lifedash "$dest"
        fi
    fi
}

# Place the directory, merge the managed provider block, and keep mode 0640.
# A prefixed install skips chown so shell tests can run without root.
lifedash_opencode_config_install() {
    local prefix=${1:-}
    local dir dest live=0
    [[ -z $prefix ]] && live=1
    lifedash_opencode_config_place "$prefix" || return 1
    dir="${prefix}/etc/lifedash/opencode"
    dest="${dir}/opencode.json"
    lifedash_opencode_write "$dest" || return 1
    lifedash_opencode_refuse_symlink "$dest" || return 1
    lifedash_opencode_refuse_symlink "$dir" || return 1
    chmod 0640 "$dest"
    chmod 2750 "$dir"
    if [[ $live -eq 1 ]]; then
        chown lifedash:lifedash "$dir" "$dest"
    fi
}

# OpenClaw talks to Ollama's native API, not the OpenAI-compatible /v1 URL.
# The gateway block is loopback-only and this installer does not start it.
# ollama-local is the documented placeholder for a local daemon, not a secret.
lifedash_openclaw_config() {
    local model context
    model=$(lifedash_agent_model)
    context=$(lifedash_agent_context)
    cat <<EOF
{
  "models": {
    "providers": {
      "ollama": {
        "baseUrl": "http://127.0.0.1:11434",
        "apiKey": "ollama-local",
        "api": "ollama",
        "models": [
          {
            "id": "$model",
            "name": "Life-Dashboard coder",
            "input": ["text"],
            "contextTokens": $context,
            "params": {
              "num_ctx": $context
            }
          }
        ]
      }
    }
  },
  "agents": {
    "defaults": {
      "model": {
        "primary": "ollama/$model"
      }
    }
  },
  "gateway": {
    "mode": "local",
    "bind": "loopback",
    "port": 18789
  }
}
EOF
}

# 0.0.0.0/0 and ::/0 would publish OpenCode past the LAN.
lifedash_opencode_cidr_wildcard() {
    case $1 in
        0.0.0.0/0|::/0) return 0 ;;
    esac
    return 1
}

# An IPv4 LAN CIDR. A /0 network is not a LAN.
lifedash_opencode_lan_cidr_ok() {
    local c=$1 prefix
    lifedash_opencode_cidr_wildcard "$c" && return 1
    [[ $c =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}/[0-9]{1,2}$ ]] || return 1
    prefix=${c##*/}
    [[ $prefix -ge 1 && $prefix -le 32 ]]
}

# LAN_CIDR and ALLOW_CIDRS from a provision.conf, one CIDR per line.
lifedash_opencode_conf_cidrs() {
    local file=$1 line value c
    [[ -f $file ]] || return 0
    while IFS= read -r line || [[ -n $line ]]; do
        case $line in
            LAN_CIDR=*|ALLOW_CIDRS=*)
                value=${line#*=}
                value=${value#\'}
                value=${value%\'}
                value=${value#\"}
                value=${value%\"}
                # printf %q writes a space as backslash-space. Drop those
                # escapes so two CIDRs stay two CIDRs.
                value=${value//\\/}
                for c in $value; do
                    [[ -n $c ]] && printf '%s\n' "$c"
                done
                ;;
        esac
    done < "$file"
}

# CIDRs already allowed to 22, 80, or 443. Those are the LAN sources.
lifedash_opencode_ufw_lan_cidrs() {
    local status=$1 line cidr
    while IFS= read -r line; do
        [[ $line =~ ^[[:space:]]*(22|80|443)/tcp[[:space:]]+ALLOW[[:space:]]+([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+/[0-9]+) ]] || continue
        cidr=${BASH_REMATCH[2]}
        lifedash_opencode_lan_cidr_ok "$cidr" || continue
        printf '%s\n' "$cidr"
    done <<<"$status"
}

lifedash_opencode_ufw_has_4096() {
    local status=$1 cidr=$2 line
    while IFS= read -r line; do
        [[ $line == *4096/tcp* && $line == *" $cidr"* ]] && return 0
    done <<<"$status"
    return 1
}

# When UFW is active, allow TCP 4096 from the provisioned LAN CIDR, or from
# the existing 22/80/443 sources. A wildcard is refused. With no safe CIDR,
# say so instead of opening the port.
lifedash_opencode_ufw_ensure() {
    local status conf line src
    local -a cidrs=()
    conf=${OPENCODE_UFW_CONF:-/etc/lifedash/provision.conf}
    if [[ -n ${OPENCODE_UFW_STATUS_FILE:-} ]]; then
        status=$(cat "$OPENCODE_UFW_STATUS_FILE")
    elif command -v ufw >/dev/null 2>&1; then
        status=$(ufw status 2>/dev/null || true)
    else
        return 0
    fi
    [[ $status == *'Status: active'* ]] || return 0
    if [[ -f $conf ]]; then
        while IFS= read -r line; do
            [[ -n $line ]] && cidrs+=("$line")
        done < <(lifedash_opencode_conf_cidrs "$conf")
    fi
    if [[ ${#cidrs[@]} -eq 0 ]]; then
        while IFS= read -r line; do
            [[ -n $line ]] && cidrs+=("$line")
        done < <(lifedash_opencode_ufw_lan_cidrs "$status")
    fi
    local allowed=0
    if [[ ${#cidrs[@]} -gt 0 ]]; then
        for src in "${cidrs[@]}"; do
            if lifedash_opencode_cidr_wildcard "$src"; then
                echo "opencode serve: refusing UFW allow for 4096 from $src" >&2
                continue
            fi
            lifedash_opencode_lan_cidr_ok "$src" || continue
            if lifedash_opencode_ufw_has_4096 "$status" "$src"; then
                allowed=1
                continue
            fi
            if ufw allow from "$src" to any port 4096 proto tcp comment "lifedash: 4096 from $src" >/dev/null; then
                echo "opencode serve: UFW allows TCP 4096 from $src"
                allowed=1
            else
                echo "opencode serve: UFW did not allow TCP 4096 from $src" >&2
            fi
        done
    fi
    if [[ $allowed -eq 0 ]]; then
        echo "opencode serve: UFW is active and port 4096 has no LAN allow. Set LAN_CIDR in /etc/lifedash/provision.conf, or add: ufw allow from <lan-cidr> to any port 4096 proto tcp" >&2
    fi
}

# Stamp written before lifedash_install_runtime_units overwrites the unit.
# The later ensure process is separate, so a shell variable would not survive.
lifedash_opencode_restart_stamp() {
    printf '%s\n' "${OPENCODE_SERVE_RESTART_STAMP:-/var/lib/lifedash/opencode-serve.unit-changed}"
}

# Call before the installed unit is replaced. cmp in the later ensure sees
# matching files once this copy has landed.
lifedash_opencode_mark_unit_change() {
    local src=$1 dest=$2 stamp
    [[ -f $src && -f $dest ]] || return 0
    cmp -s "$src" "$dest" && return 0
    stamp=$(lifedash_opencode_restart_stamp)
    mkdir -p "$(dirname "$stamp")"
    : > "$stamp"
}

# The running process, or a test stand-in. NUL separators become spaces.
lifedash_opencode_serve_cmdline() {
    local pid
    if [[ -n ${OPENCODE_SERVE_CMDLINE_FILE:-} ]]; then
        [[ -r ${OPENCODE_SERVE_CMDLINE_FILE} ]] || return 1
        tr '\0' ' ' < "${OPENCODE_SERVE_CMDLINE_FILE}"
        return 0
    fi
    pid=$(systemctl show -p MainPID --value opencode-serve.service 2>/dev/null || true)
    [[ $pid =~ ^[1-9][0-9]*$ ]] || return 1
    [[ -r /proc/$pid/cmdline ]] || return 1
    tr '\0' ' ' < "/proc/$pid/cmdline"
}

# Restart a running unit when the file changed, including when an earlier
# step in this deploy already copied it. try-restart runs ExecStartPre, so
# an empty OPENCODE_SERVER_PASSWORD still refuses to start. A stopped unit
# is left stopped.
lifedash_opencode_serve_refresh() {
    local changed=$1 reload="" stamp restart=0 cmd
    stamp=$(lifedash_opencode_restart_stamp)
    # Read this before daemon-reload. The reload clears the flag.
    reload=$(systemctl show -p NeedDaemonReload --value opencode-serve.service 2>/dev/null || true)
    systemctl daemon-reload
    if [[ $changed -eq 1 || $reload == yes || -f $stamp ]]; then
        restart=1
    fi
    if systemctl is-active --quiet opencode-serve.service; then
        if [[ $restart -eq 0 ]]; then
            if cmd=$(lifedash_opencode_serve_cmdline); then
                [[ $cmd == *'--hostname 0.0.0.0'* ]] || restart=1
            fi
        fi
        if [[ $restart -eq 1 ]]; then
            rm -f "$stamp"
            if systemctl try-restart opencode-serve.service; then
                echo "opencode serve: unit updated, restarted on 0.0.0.0:4096"
                return 0
            fi
            echo "opencode serve: unit updated, restart refused by the password guard" >&2
            return 1
        fi
        echo "opencode serve: unit unchanged, left running on 0.0.0.0:4096"
        return 0
    fi
    rm -f "$stamp"
    echo "opencode serve: unit installed, left stopped"
}

# True when the serve env file has a non-empty password. The value is not printed.
lifedash_opencode_serve_password_ready() {
    local file=$1 line value
    [[ -f $file ]] || return 1
    line=$(grep -E '^OPENCODE_SERVER_PASSWORD=' "$file" | head -n1 || true)
    [[ -n $line ]] || return 1
    value=${line#OPENCODE_SERVER_PASSWORD=}
    value=${value#\"}
    value=${value%\"}
    [[ -n $value ]]
}

# Install the read-only reviewer beside the interactive OpenCode config.
# Does not write /etc/lifedash/opencode/opencode.json (deploy rewrites that file)
# or the legacy /etc/lifedash/opencode.json, and does not write opencode-serve.env.
# The unit is reloaded and left stopped, so a missing password cannot fail deploy.
# Pass a prefix as the second argument
# to install under a temp root without systemctl (shell tests).
# OPENCODE_SERVE_FORCE_REFRESH=1 still reloads a prefixed install, so a test
# can run the copy-then-ensure order without root.
lifedash_opencode_review_install() {
    local app=$1
    local dest=${2:-}
    local src=$app/deploy/opencode-review
    local etc state bin unit_dir live=0
    [[ -f $src/opencode.json && -f $src/agents/pr-reviewer.md && -f $src/agents/pr-reviewer.prompt.md ]] || {
        echo "opencode review: config files are missing under $src" >&2
        return 1
    }
    [[ -f $app/deploy/bin/lifedash-preflight && -f $app/deploy/systemd/opencode-serve.service ]] || {
        echo "opencode review: preflight or the serve unit is missing under $app" >&2
        return 1
    }
    if [[ -z $dest ]]; then
        live=1
        [[ $EUID -eq 0 ]] || {
            echo "opencode review: run as root" >&2
            return 1
        }
        if ! id lifedash >/dev/null 2>&1; then
            echo "opencode review: the lifedash user is missing, so the reviewer was not installed" >&2
            return 0
        fi
    fi
    etc="${dest}/etc/lifedash"
    state="${dest}/var/lib/lifedash/preflight"
    bin="${dest}/usr/local/bin"
    unit_dir="${dest}/etc/systemd/system"

    lifedash_opencode_review_place() {
        local owner=$1
        shift
        if [[ $live -eq 1 ]]; then
            install -o "$owner" -g lifedash "$@"
        else
            install "$@"
        fi
    }

    lifedash_opencode_review_place root -d -m 0750 "$etc/opencode-review" "$etc/opencode-review/agents"
    lifedash_opencode_review_place root -m 0640 "$src/opencode.json" "$etc/opencode-review/opencode.json"
    lifedash_opencode_review_place root -m 0640 "$src/agents/pr-reviewer.md" "$etc/opencode-review/agents/pr-reviewer.md"
    lifedash_opencode_review_place root -m 0640 "$src/agents/pr-reviewer.prompt.md" "$etc/opencode-review/agents/pr-reviewer.prompt.md"
    lifedash_opencode_review_place root -m 0640 "$src/opencode-serve.env.example" "$etc/opencode-serve.env.example"
    lifedash_opencode_review_place lifedash -d -m 0750 "$state" "$state/runs" "$state/worktrees"
    install -d -m 0755 "$bin" "$unit_dir"
    install -m 0755 "$app/deploy/bin/lifedash-preflight" "$bin/lifedash-preflight"
    local unit_path=$unit_dir/opencode-serve.service
    local changed=0
    if ! cmp -s "$app/deploy/systemd/opencode-serve.service" "$unit_path"; then
        changed=1
    fi
    install -m 0644 "$app/deploy/systemd/opencode-serve.service" "$unit_path"

    if [[ $live -eq 1 || -n ${OPENCODE_SERVE_FORCE_REFRESH:-} ]]; then
        lifedash_opencode_serve_refresh "$changed"
        if ! lifedash_opencode_serve_password_ready "$etc/opencode-serve.env"; then
            echo "opencode serve: set OPENCODE_SERVER_PASSWORD in $etc/opencode-serve.env; the unit stays stopped"
        fi
    fi
}

# Install the CLIs, point them at loopback Ollama, and start the Hermes gateway.
# OpenClaw is the CLI only: no onboarding, no channel login, no gateway daemon.
# A failed upstream installer does not stop deploy. Ollama itself is untouched.
lifedash_local_agents_ensure() {
    local app=${1:-/srv/lifedash/app}
    local hermes_home=/var/lib/lifedash/hermes
    local opencode_home=/var/lib/lifedash/opencode
    local openclaw_home=/var/lib/lifedash/openclaw
    local hermes_bin=$hermes_home/.local/bin/hermes
    local opencode_bin=$opencode_home/.opencode/bin/opencode
    local openclaw_bin=$openclaw_home/bin/openclaw
    local envfile=$hermes_home/.env
    local key python plan
    [[ $EUID -eq 0 ]] || {
        echo "local agents: run as root" >&2
        return 1
    }
    if ! id lifedash >/dev/null 2>&1; then
        echo "local agents: the lifedash user is missing, so Hermes was not installed" >&2
        return 0
    fi
    install -d -o lifedash -g lifedash -m 0750 "$hermes_home"
    install -d -o lifedash -g lifedash -m 0755 "$opencode_home"
    install -d -o lifedash -g lifedash -m 0750 "$openclaw_home"
    # 0755 and root-owned. Group and other can traverse, not create files.
    install -d -m 0755 /etc/lifedash
    lifedash_opencode_config_install ""
    if ! key=$(lifedash_hermes_existing_key "$envfile"); then
        key=$(openssl rand -hex 32)
    fi
    lifedash_hermes_config > "$hermes_home/config.yaml"
    lifedash_hermes_env "$key" > "$envfile"
    chmod 0640 "$hermes_home/config.yaml"
    chmod 0600 "$envfile"
    chown lifedash:lifedash "$hermes_home/config.yaml" "$envfile"
    unset key

    if [[ ! -x $hermes_bin ]]; then
        if ! command -v curl >/dev/null 2>&1; then
            echo "hermes: curl is not installed, so the installer did not run"
        else
            echo "hermes: installing from https://hermes-agent.nousresearch.com/install.sh"
            if ! curl -fsSL https://hermes-agent.nousresearch.com/install.sh \
                | env HOME="$hermes_home" HERMES_HOME="$hermes_home" DEBIAN_FRONTEND=noninteractive \
                    bash -s -- --non-interactive --skip-browser --skip-computer-use; then
                echo "hermes: the installer failed"
            fi
        fi
    fi
    if [[ ! -x $opencode_bin ]]; then
        if ! command -v curl >/dev/null 2>&1; then
            echo "opencode: curl is not installed, so the installer did not run"
        else
            echo "opencode: installing from https://opencode.ai/install"
            if ! curl -fsSL https://opencode.ai/install \
                | env HOME="$opencode_home" DEBIAN_FRONTEND=noninteractive \
                    bash -s -- --no-modify-path; then
                echo "opencode: the installer failed"
            fi
        fi
    fi
    if [[ ! -x $openclaw_bin ]]; then
        if ! command -v curl >/dev/null 2>&1; then
            echo "openclaw: curl is not installed, so the installer did not run"
        else
            echo "openclaw: installing the CLI under $openclaw_home (no gateway daemon)"
            if ! curl -fsSL --proto '=https' --tlsv1.2 https://openclaw.ai/install-cli.sh \
                | env HOME="$openclaw_home" OPENCLAW_HOME="$openclaw_home" OPENCLAW_NO_ONBOARD=1 \
                    DEBIAN_FRONTEND=noninteractive \
                    bash -s -- --no-onboard --prefix "$openclaw_home"; then
                echo "openclaw: the installer failed"
            fi
        fi
    fi

    # The installer keeps an existing config.yaml. Write again so a re-run
    # still pins the Ollama endpoint after the installer has created the tree.
    lifedash_hermes_config > "$hermes_home/config.yaml"
    chmod 0640 "$hermes_home/config.yaml"
    lifedash_openclaw_config > "$openclaw_home/openclaw.json"
    install -d -o lifedash -g lifedash -m 0750 "$openclaw_home/.openclaw"
    lifedash_openclaw_config > "$openclaw_home/.openclaw/openclaw.json"
    chmod 0640 "$openclaw_home/openclaw.json" "$openclaw_home/.openclaw/openclaw.json"
    chown -R lifedash:lifedash "$hermes_home" "$opencode_home" "$openclaw_home"
    chmod 0750 "$hermes_home" "$openclaw_home"
    chmod 0600 "$envfile" 2>/dev/null || true
    chmod 0755 "$opencode_home"

    install -m 0755 "$app/deploy/bin/lifedash-hermes" /usr/local/bin/hermes
    install -m 0755 "$app/deploy/bin/lifedash-opencode" /usr/local/bin/opencode
    install -m 0755 "$app/deploy/bin/lifedash-openclaw" /usr/local/bin/openclaw
    install -m 0644 "$app/deploy/systemd/lifedash-hermes-gateway.service" /etc/systemd/system/lifedash-hermes-gateway.service
    install -m 0644 "$app/deploy/systemd/lifedash-agent-model.service" /etc/systemd/system/lifedash-agent-model.service
    install -m 0644 "$app/deploy/systemd/lifedash-agent-model.timer" /etc/systemd/system/lifedash-agent-model.timer
    systemctl daemon-reload
    if [[ -x $hermes_bin ]]; then
        if systemctl enable --now lifedash-hermes-gateway.service; then
            systemctl try-restart lifedash-hermes-gateway.service || true
            echo "hermes: gateway on 127.0.0.1:8642"
        else
            echo "hermes: gateway did not start — systemctl status lifedash-hermes-gateway"
        fi
    else
        echo "hermes: gateway not started (the hermes command is missing)"
    fi
    if [[ -x $opencode_bin ]]; then
        echo "opencode: installed ($(basename "$opencode_bin") on PATH via /usr/local/bin/opencode)"
    else
        echo "opencode: the command is missing"
    fi
    if [[ -x $openclaw_bin ]]; then
        echo "openclaw: CLI installed (gateway daemon not started)"
    else
        echo "openclaw: the command is missing"
    fi
    systemctl enable lifedash-agent-model.timer >/dev/null
    systemctl start --no-block lifedash-agent-model.timer >/dev/null || true
    systemctl start --no-block lifedash-agent-model.service || true
    python=/srv/lifedash/venv/bin/python
    if [[ -x $python ]]; then
        plan=$(PYTHONPATH="$app/services" "$python" -m lifedash.ollama_models plan 2>/dev/null || true)
        if lifedash_agent_should_pull "$plan"; then
            echo "local agents: pulling $(lifedash_agent_base_model) in the background"
        else
            echo "local agents: hardware is below the 7B tier, so $(lifedash_agent_model) was not queued"
        fi
    fi
    lifedash_opencode_review_install "$app"
    lifedash_opencode_ufw_ensure
}
