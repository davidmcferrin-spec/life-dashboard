#!/usr/bin/env bash
# The backup takes its settings from the dashboard, and only the names it knows.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
# shellcheck source=deploy/lib/backup.sh
source "$root/deploy/lib/backup.sh"

fail() { echo "FAIL: $*" >&2; exit 1; }

# shellcheck disable=SC2016  # the text must stay as it is
lifedash_backup_import <<< 'RESTIC_REPOSITORY=s3:https://s3.example.com/box/lifedash-backups
RESTIC_PASSWORD=a=b$(touch /tmp/no)=
LOCAL_KEEP_DAYS=5' || fail "known names were refused"
# shellcheck disable=SC2016
[[ $RESTIC_PASSWORD == 'a=b$(touch /tmp/no)=' ]] || fail "a value was changed or run"
[[ $(bash -c 'echo "$LOCAL_KEEP_DAYS"') == 5 ]] || fail "a value was not exported"
if (lifedash_backup_import <<< 'PATH=/tmp/evil'); then
    fail "an unknown name was taken"
fi

[[ $(lifedash_backup_line $'first\nFatal: "x" \\ no\n\n') == "'x'  no" ]] || fail "the reason is not one safe line"

[[ -z $(lifedash_backup_line '') ]] || fail "no reason is an empty line"

[[ -z $(git -C "$root" ls-files | grep 'backup\.env' || true) ]] || fail "the backup has an env file again"

echo "ok"
