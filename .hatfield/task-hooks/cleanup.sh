#!/usr/bin/env bash
set -euo pipefail
# Never-started TODO tasks have no checkout or owned stacks to stop.
if [[ -z "${HATFIELD_TASK_WORKTREE:-}" && "${HATFIELD_TASK_SETUP_ATTEMPTED:-}" == "0" ]]; then
    printf 'No task workspace was provisioned; no owned stacks to clean.\n'
    exit 0
fi
: "${HATFIELD_PROJECT_ROOT:?}" "${HATFIELD_TASK_WORKTREE:?}"
if [[ "$HATFIELD_TASK_WORKTREE" == "$HATFIELD_PROJECT_ROOT" ]]; then
    printf 'Refusing to clean the primary checkout as a task workspace.\n' >&2
    exit 1
fi
# Never fall back to the primary cwd or guess container names after workspace loss.
# A refusal keeps Hatfield recovery pending instead of claiming unverified cleanup.
if [[ ! -d "$HATFIELD_TASK_WORKTREE" || ! -x "$HATFIELD_TASK_WORKTREE/vendor/bin/castor" ]]; then
    printf 'Restore the task checkout and its locked Castor before retrying owned-stack cleanup.\n' >&2
    exit 1
fi
cd -- "$HATFIELD_TASK_WORKTREE"
# Attempt every stop even if one fails; any failure keeps recovery pending.
status=0
vendor/bin/castor browser:stack:stop || status=1
vendor/bin/castor dev:stack:stop || status=1

# Demo and smoke stacks use other project names. Compose labels each container with the
# exact directory it was started from, so this selects only this worktree's projects.
projects=$(docker ps --all --filter "label=com.docker.compose.project.working_dir=$HATFIELD_TASK_WORKTREE" \
    --format '{{.Label "com.docker.compose.project"}}' | sort -u)
while IFS= read -r project; do
    [[ -n "$project" ]] || continue
    # Every container of the project must be ours and temporary: a project name can be shared
    # with another checkout, and an automatic restart policy marks an explicit deployment.
    containers=$(docker ps --all --quiet --filter "label=com.docker.compose.project=$project" \
        | xargs docker inspect --format '{{.HostConfig.RestartPolicy.Name}} {{index .Config.Labels "com.docker.compose.project.working_dir"}}')
    if grep -qvxF -- "no $HATFIELD_TASK_WORKTREE" <<<"$containers"; then
        printf 'Refusing to remove %s: it is deployed or shared with another checkout. Resolve it manually.\n' "$project" >&2
        status=1
        continue
    fi
    # No --volumes: containers and private networks only.
    docker compose --project-name "$project" down --remove-orphans </dev/null || status=1
done <<<"$projects"
exit "$status"
