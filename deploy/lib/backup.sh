# shellcheck shell=bash
# Helpers for deploy/bin/lifedash-backup. Sourced, never run.

# Export what scripts/backup-settings.php printed on stdin. Any other name is refused,
# since this runs as root.
lifedash_backup_import() {
    local line name
    while IFS= read -r line; do
        name=${line%%=*}
        case "$name" in
            LOCAL_KEEP_DAYS | RESTIC_REPOSITORY | RESTIC_PASSWORD | AWS_ACCESS_KEY_ID | AWS_SECRET_ACCESS_KEY | \
                RCLONE_CONFIG_DROPBOX_TYPE | RCLONE_CONFIG_DROPBOX_CLIENT_ID | RCLONE_CONFIG_DROPBOX_CLIENT_SECRET | RCLONE_CONFIG_DROPBOX_TOKEN)
                export "$name=${line#*=}"
                ;;
            *) return 1 ;;
        esac
    done
}

# One short line that is safe inside a JSON string.
lifedash_backup_line() {
    local text
    text=$(printf '%s' "$1" | sed -e '/^[[:space:]]*$/d' -e 's/Fatal: //' -e 's/create repository at [^ ]* failed: //' | tail -n 1 | tr '"' "'" | tr -cd '\40-\133\135-\176')
    printf '%s' "${text:0:180}"
}
