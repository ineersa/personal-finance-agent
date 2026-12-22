#!/usr/bin/env bash
set -euo pipefail
# Hatfield sets cwd to the task at review, and the merged primary at completion.
# The gate starts this checkout's browser stack; stop it on success, failure or interruption.
stop_browser_stack() {
    local status=$?
    trap - EXIT
    vendor/bin/castor browser:stack:stop || ((status)) || status=1
    exit "$status"
}
trap stop_browser_stack EXIT
vendor/bin/castor check
