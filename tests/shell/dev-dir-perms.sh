#!/usr/bin/env bash
# The GitHub checkout root is created group-writable without touching files inside it.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
# shellcheck source=deploy/bin/lifedash-perms
source "$root/deploy/bin/lifedash-perms"

fail() { echo "FAIL: $*" >&2; exit 1; }

grep -q 'LIFEDASH_DEV_DIR:-/srv/dev/sandbox' "$root/deploy/bin/lifedash-perms" || fail "default dev dir is not /srv/dev/sandbox"
grep -q 'lifedash_prepare_dev_dir' "$root/deploy/bin/lifedash-perms" || fail "dev dir setup is not called"
[[ -x $root/deploy/bin/lifedash-perms ]] || fail "lifedash-perms is not executable"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
parent=$tmp/srv/dev
sandbox=$parent/sandbox
mkdir -p "$parent"
echo keep > "$parent/untouched.txt"
chmod 0600 "$parent/untouched.txt"
before_parent_file=$(stat -c '%a %U %G' "$parent/untouched.txt")

USER_=$(id -gn)
LIFEDASH_DEV_DIR=$sandbox
lifedash_prepare_dev_dir

[[ -d $sandbox ]] || fail "sandbox was not created"
[[ $(stat -c '%a' "$sandbox") == 2775 ]] || fail "sandbox mode is $(stat -c '%a' "$sandbox")"
[[ $(stat -c '%G' "$sandbox") == "$USER_" ]] || fail "sandbox group is $(stat -c '%G' "$sandbox")"
parent_mode=$(stat -c '%a' "$parent")
if (( (8#$parent_mode & 8#001) == 0 )); then
    fail "parent is not traversable by others ($parent_mode)"
fi
if (( (8#$parent_mode & 8#050) != 8#050 )); then
    fail "parent is not group readable and executable ($parent_mode)"
fi
[[ $(stat -c '%G' "$parent") == "$USER_" ]] || fail "parent group was not set"
[[ $(stat -c '%a %U %G' "$parent/untouched.txt") == "$before_parent_file" ]] || fail "a file in /srv/dev was changed"

mkdir -p "$sandbox/existing"
echo nested > "$sandbox/existing/file.txt"
chmod 0700 "$sandbox/existing"
chmod 0600 "$sandbox/existing/file.txt"
nested_before=$(stat -c '%a %U %G' "$sandbox/existing")
file_before=$(stat -c '%a %U %G' "$sandbox/existing/file.txt")
lifedash_prepare_dev_dir
[[ $(stat -c '%a %U %G' "$sandbox/existing") == "$nested_before" ]] || fail "an existing checkout was chmodded"
[[ $(stat -c '%a %U %G' "$sandbox/existing/file.txt") == "$file_before" ]] || fail "a file inside the sandbox was changed"
[[ $(stat -c '%a' "$sandbox") == 2775 ]] || fail "a second run changed the sandbox mode"

echo ok
