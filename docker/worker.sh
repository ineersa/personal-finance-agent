#!/bin/sh
# Start a fresh worker after each clean exit (time/memory limit or messenger:stop-workers).
# Any failure ends the container instead: only an explicit Docker restart policy may retry it.
worker=
trap 'kill -TERM "$worker" 2>/dev/null; wait "$worker"; exit "$?"' TERM INT
while :; do
    php bin/console app:messenger:consume "$@" &
    worker=$!
    wait "$worker" || exit "$?"
done
