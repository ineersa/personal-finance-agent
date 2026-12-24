#!/bin/sh
# Serves `hatfield acp` on a private socket: the chat worker keeps one connection, and the process ends with it.
set -eu
if [ acp = "${1:-}" ]; then
    # Hatfield's other built-in tools. A newer version can add some, which the container isolates too (ADR 0041).
    excluded=agent_cancel,agent_resume,agent_retrieve,agent_steer,ask_human,hatfield_docs,session_store,subagent,view_image
    exec php /usr/local/lib/hatfield.phar acp --cwd=/hatfield/project "--tools-excluded=$excluded"
fi
# /hatfield/project/AGENTS.md holds what the owner told the assistant to remember. Never replace it here.
# The owner keeps a copy of every shared report. These are only working files.
rm -rf /hatfield/project/reports
mkdir -p "$HOME/.hatfield/skills" /hatfield/project/reports
rm -rf "$HOME/.hatfield/skills/finance"
cp -r /usr/local/share/hatfield/skills/finance "$HOME/.hatfield/skills/"
cp /usr/local/share/hatfield/SYSTEM.md "$HOME/.hatfield/SYSTEM.md"
sed "s|MODEL_NAME|$LOCAL_MODEL_NAME|" /usr/local/share/hatfield/settings.yaml > "$HOME/.hatfield/settings.yaml"
cd /hatfield/project
rm -f /run/hatfield/acp.sock
exec socat UNIX-LISTEN:/run/hatfield/acp.sock,fork,mode=600 "EXEC:sh $0 acp,nofork"
