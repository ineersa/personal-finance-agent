#!/bin/sh
# Serves `hatfield acp` on a private socket: one process per connection, which ends with it.
set -eu
export HOME=/hatfield/home
if [ acp = "${1:-}" ]; then
    # Every tool built into v0.5.1 except bash, read, write and edit. A newer version can add tools: compare this list at each upgrade (ADR 0040).
    excluded=agent_cancel,agent_resume,agent_retrieve,agent_steer,ask_human,bg_status,hatfield_docs,session_store,subagent,view_image
    exec php /usr/local/lib/hatfield.phar acp --cwd=/hatfield/project "--tools-excluded=$excluded"
fi
mkdir -p "$HOME/.hatfield" /hatfield/project
cp /usr/local/share/hatfield/SYSTEM.md "$HOME/.hatfield/SYSTEM.md"
sed "s|MODEL_NAME|$LOCAL_MODEL_NAME|" /usr/local/share/hatfield/settings.yaml > "$HOME/.hatfield/settings.yaml"
cd /hatfield/project
rm -f /run/hatfield/acp.sock
exec socat UNIX-LISTEN:/run/hatfield/acp.sock,fork,mode=600 "EXEC:sh $0 acp,nofork"
