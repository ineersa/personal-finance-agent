# Testing

## Scope and approval policy

Keep the suite small: **one happy-path scenario per implemented view or action**. A single CRUD journey may cover its related list, create, detail, edit, and delete operations. Do not duplicate those operations in separate scenarios or hide extra cases in loops and data providers.

**Running the existing checked-in suite is routine authorized validation.** This includes individual saved scenarios, `vendor/bin/castor test`, `vendor/bin/castor check`, and the standard review gate, even when existing scenarios exercise negative paths, boundaries, security, faults or recovery. Do not ask for fresh permission to run those scenarios or classify their normal suite execution as an additional special-case investigation.

**Ask for explicit permission before adding new special-case coverage or conducting additional ad hoc special-case investigations outside the existing suite.** This includes negative paths, boundary values, security matrices, fault injection, concurrency, recovery and layout permutations. Fixing a bug does not automatically authorize another regression scenario. Existing isolation, explicit provider-recording and destructive-action restrictions still apply. Database-reset tests remain excluded.

For UI/design work, implement and run the affected real-browser journeys, inspect the actual result, and present a preview or screenshots for owner design approval before launching or resuming the independent reviewer. Approval to begin implementation is not approval of the implemented design. Keep the task in progress until its actual acceptance and delivery steps are satisfied; automated checks alone do not establish visual acceptance or completion.

This policy replaces the earlier broad coverage requirements. It does not remove application authorization, validation, or privacy requirements. Do not claim that happy-path coverage proves those boundaries.

[ADR 0010](docs/adr/0010-playwright-only-testing.md) selects real Playwright browsers for application behavior. PHPUnit is the browser harness, not a separate unit, kernel, service, or API-only testing layer. Keep the existing harness and generic Castor tasks; do not add scenario-specific runners, orchestration, cross-run manifests, or supplementary datasets.

## Native-network suite

`FinanceNetworkBrowserTest` uses native Playwright against the isolated stack's real
HTTP URL and proxy address supplied by `browser:live:test`. It does not boot a kernel,
intercept requests, load fixtures or roll back database writes. Main prepares canonical
fixtures once using the existing append-only stack setup; tests never reset storage.
Each scenario opens and closes its own browser/context and signs in through `/login`.
Headed launches request a 2560×1440 window with native 1000ms slow motion and
`viewport: null`, allowing the native window content area without window-size assertions.
Headless launches use a 1920×1080 viewport without slow motion.

The non-provider journeys are AuthenticationTest, CategoryCrudTest, HomepageTest,
RuleCrudTest, SettingsTest, SourceCrudTest and UserCrudTest. CRUD creates
uniquely named records and deletes only those records through normal confirmation;
Settings restores its original preferences in `finally`. The owner additionally approved
one invalid-currency validation step within the existing SourceCrudTest scenario; this
does not authorize other negative tests. These classes need no provider calls.

Statement download is covered only within the existing live import journey, after
approval and before deleting its own uploaded statement. It checks the visible filename,
authenticated download response, uploaded CSV checksum and attachment filename, then
clicks Download. Provider interactions use genuine reviewed recordings during replay.

Run only this slice with the existing runner (stack must already be prepared):

```sh
vendor/bin/castor browser:live:test -- --filter='AuthenticationTest|CategoryCrudTest|HomepageTest|RuleCrudTest|SettingsTest|SourceCrudTest|UserCrudTest' tests/E2E
```

`test` discovers both E2E and Live native-network journeys.

## Current suite

| Scenario | Happy path |
|---|---|
| Homepage | Public landing and login link |
| Authentication | Login and logout |
| Settings | Save and reload reporting currency and money locale; verify localized money display |
| Sources | Create, list, edit, detail, delete |
| Transactions (within Live import) | List, detail, edit, reload and delete only its own approved imported transaction |
| Categories | Ordinary-owner create, list, edit, detail, delete |
| Rules | Create, list, edit, detail, delete |
| Users | Administrator create, list, edit email/password, verify login, detail, delete |
| Live import | Upload one canonical CSV, correct draft fields and classifications, save and continue editing, save and return, delete another row, approve remaining statement rows, reload corrections, view statement detail, verify and click the original CSV download, delete that uploaded statement |
| PDF import | Upload a PDF statement, read by the local model, and review its drafts |
| Finance MCP | The finance tools as a terminal client uses them |
| Chat | Ask for a chart of last month's spending by category, compare it with the canonical statement, reload, ask a follow-up, ask about an attached CSV, ask about a pasted image, ask for a PDF report, reload, download the report, delete the chat |

CRUD and authentication views are in `tests/E2E/`; imports, the finance tools and the chat are in `tests/Live/`. Jev and the local model answer from genuine recordings. The application, worker, broker, Mercure, chart service and Hatfield are real. Apart from the owner-approved invalid currency step for sources, the journeys do not cover invalid submissions, repeated approval, ownership attacks, failures, redelivery, hostile input or concurrent processing. Those require separate permission. Reset remains untested by owner instruction.

## Prepare the tooling runtime

Use Linux amd64, Docker, Docker Compose 2.24.4 or newer, Git, and host PHP 8.5 CLI with PCNTL/POSIX. Castor owns application runtime selection. Only owner-requested headed runs need display access and host `xauth`.

If `vendor/bin/castor` is missing, bootstrap the locked dependencies once:

```sh
 docker build --target frankenphp_dev -t personal-finance-agent-bootstrap .
 docker run --rm --user "$(id -u):$(id -g)" --volume "$PWD:/app" --entrypoint composer personal-finance-agent-bootstrap install --no-interaction
```

Then use the host Castor entry point:

```sh
vendor/bin/castor tooling:prepare
vendor/bin/castor cs:fix
vendor/bin/castor test
vendor/bin/castor qa:static
```

`tooling:prepare` builds the development tooling image, installs locked dependencies and Chromium. Its disposable containers run as the host UID/GID. Private browser/tooling files live under ignored `var/tooling/`. Do not invoke another PHP runner around Castor.

### Upgrade the shared development proxy

Only with explicit authorization for a brief outage of **all preview URLs**, run these from the checkout containing the upgraded Dockerfile:

```sh
vendor/bin/castor dev:stack:up                 # Build/start this checkout's new development image first.
vendor/bin/castor dev:proxy:stop --for-upgrade # Stop/remove only the ownership-verified shared proxy container.
vendor/bin/castor dev:stack:up                 # Recreate the proxy from this checkout's image and retained routes.
```

The second startup reuses the prepared build cache. Other checkout stacks keep running; the shared network, route registry, databases, credentials, uploads and volumes are preserved. Normal `dev:proxy:stop` still refuses registered routes and only stops its container. There is no automatic rollback; if recreation fails, correct the reported error and rerun the final command from the prepared checkout.

## Running tests

`vendor/bin/castor test` prepares the checkout-owned stack, migrations and initial append-only canonical fixtures, then runs all E2E and Live native-network scenarios headlessly. Recording mode is rejected. Native PHPUnit arguments go after `--`:

```sh
vendor/bin/castor test -- tests/E2E/SourceCrudTest.php
vendor/bin/castor test -- --list-tests
```

Castor must not hardcode test filenames, method filters, or scenario selection. PHPUnit owns test discovery and selection. There is no per-scenario Castor task or custom test coordinator.

Use `test --headed` or `check --headed` only when the owner requests a visible run. Missing display access blocks a requested headed run; it does not justify silently changing modes.

Run `cs:fix`, relevant saved happy-path scenarios, and `qa:static` after code changes. The task workflow runs the literal `castor check` as the sole combined full browser/static gate at CODE-REVIEW. Do not run it prematurely during task-start. The default gate starts the real isolated application but never makes hosted model calls.

Report actual elapsed time, results, and any gaps. Do not inflate assertion counts or add test matrices. Routine validation must stay short; ask permission before expanding its scope or runtime. Run only against an idle checkout-owned browser stack: default preparation stops the owned workers, clears/rebuilds the test container, migrates and prepares fixtures, then starts the workers before browser execution. This prevents long-lived workers retaining removed test service overrides. Preparation failure may leave the workers stopped; inspect the printed report rather than retrying providers.

## Fixtures and isolation

Both development and tests use the canonical `fixtures/central/*.yaml` account definitions and `fixtures/*.yaml` tenant definitions. Do not create a supplementary test dataset or mutate development data for verification. Manual currency-rate CRUD and its scenario have been removed; rates are maintained by canonical history and ECB refresh.

Native-network storage is isolated under `var/browser-live/browser/`: central identity,
tenant finance files, broker and chart documents belong to this checkout's stack.
The first bootstrap uses Doctrine migrations and native append-only canonical Alice
loading; existing storage is never purged. DAMA remains installed, but neither it nor
Alice transaction rollback isolates independent workers. Each journey deletes only its
own UI-created records; no kernel interception, synthetic session bypass or service
substitution remains.

The tenant redesign uses a clean fixture-backed development cutover, not an upgrade converter. Before resetting existing disposable dev/test databases, main must verify exact paths and active stack ownership. Do not delete uploads, unrelated volumes or another checkout's data. Fresh storage applies central migrations normally; fixture loading provisions tenant schemas automatically. For subsequent finance migrations, use `vendor/bin/castor app:console -- app:tenant:migrate` (or the matching browser-stack console). Generate finance migrations with `doctrine:migrations:diff --em=finance --configuration=config/migrations/finance.yaml` through Castor's isolated-database option, not against published tenant files.

Every journey signs in through the real login form. Filesystem cleanup is through
the application's owned deletion actions, never broad directory cleanup.

## Manual live preview

For owner walkthroughs and free-form chat testing, use the task checkout's normal development stack: `vendor/bin/castor dev:stack:up`, then share its printed URL (without `.browser.`). It uses the real services, not recordings. Set `LOCAL_MODEL_URL` and `LOCAL_MODEL_NAME` in the shell first; without them the chat cannot answer. Never enable recording just to provide a manual preview.

After changing worker code or streamed templates, warm this checkout's dev cache with `vendor/bin/castor dev:cache:warmup`, then request native graceful worker refresh with `vendor/bin/castor app:console -- messenger:stop-workers --env=dev`. Messenger requests a clean exit and `docker/worker.sh` starts a fresh worker in the same container; verify the checkout-scoped `dev:stack:status` report rather than treating the cache-signal acknowledgement as restart proof. This also restarts the chat worker, which cuts running replies. Do not restart unrelated stacks.

The system prompt, the finance skill, `docker/hatfield/start.sh` and `docker/hatfield/settings.yaml` are part of the Hatfield image. Run `dev:stack:up` again after changing them. The volume with the conversations is kept.

## Isolated live stack

Use checkout-scoped tasks and their printed URL. Do not invent ports, Compose project names, or routing environment variables.

This is the automated browser-test stack. “Live” here means real application/worker/broker/Mercure/MCP processes, not live hosted AI calls: routine saved tests replay genuine reviewed recordings. A question without a recording fails, so do not hand this URL to the owner as a chat preview; use the development stack above.

```sh
vendor/bin/castor browser:stack:up
vendor/bin/castor browser:stack:status
```

For a fresh isolated stack, migrate and append the canonical fixtures once:

```sh
vendor/bin/castor browser:stack:console -- doctrine:migrations:migrate --no-interaction
vendor/bin/castor browser:stack:console -- hautelook:fixtures:load --append --no-interaction
```

Do not rerun fixture loading over existing fixture identities or purge data to make it pass. Use `admin@test.com / admin` or `demo@test.com / demo`.

After changing worker code or streamed templates, run `vendor/bin/castor browser:stack:restart-worker` before the live journey. It restarts only this checkout's isolated browser workers, leaving the web preview, broker and storage intact.

For explicitly authorized abrupt-worker diagnostics only, `vendor/bin/castor browser:stack:restart-worker --force` sends SIGKILL to this isolated worker before restarting it. This is not a saved recovery guarantee: native Messenger redelivery may repeat work, and a chat reply that is cut is not resumed (ADR 0041). After an approved broker configuration change, with no active owned work, `vendor/bin/castor browser:stack:restart-broker` restarts only that broker and preserves storage; the current reservation is 90 seconds with 5-second worker keepalive. Neither command purges storage or queued jobs. Do not run crash-point or concurrency checks without explicit permission.

Changing the system prompt, the finance skill, the tool descriptions or the Hatfield version changes the requests to the model. The chat journey then fails until its answers are [recorded again](#recorded-model-answers).

Additional fault/recovery scenarios require explicit owner approval. A fresh HTTP 200 is not proof of SSE delivery; report transport and UI outcomes separately.

Run the relevant live journey, then stop the owned stack when it is no longer needed:

```sh
vendor/bin/castor browser:live:test -- tests/Live/HatfieldChatTest.php
# Separately, when validating imports:
vendor/bin/castor browser:live:test -- tests/Live/StatementImportTest.php
vendor/bin/castor browser:stack:stop
```

`browser:stack:stop` runs Compose `down` without `--volumes`, removing this stack's containers and private networks and unregistering its route. Named volumes and bind-mounted storage (including `var/browser-live`) remain intact, as do the shared proxy, its external network, and other stacks. It does not run a global prune or reset test data.

### Container restarts and orphaned stacks

Development, browser and demo containers have no Docker restart policy, so they stay down after a daemon or machine restart. `docker/worker.sh` replaces the worker after its hourly limit or `messenger:stop-workers`. A worker failure, such as an unreachable broker, stops its container instead of looping. `stack:status` lists stopped services; run `stack:up` to start them again. `vendor/bin/castor compose:check`, part of `qa:static`, verifies the merged policies.

A permanent deployment sets `FINANCE_RESTART_POLICY=unless-stopped` in its private environment file.

If `stack:up` reports that the broker exited after a crash or power loss, a leftover `broker.sock` may be blocking it. Follow the [stale endpoint procedure](vendor/ineersa/sqlite-queue/docs/operations.md#recover-a-stale-endpoint); never delete the socket while a broker is running.

Changing Compose files does not update existing containers. List this repository's containers with their policy and source directory:

```sh
docker ps --all --quiet --filter label=com.docker.compose.project | xargs docker inspect --format \
  '{{index .Config.Labels "com.docker.compose.project"}} {{.HostConfig.RestartPolicy.Name}} {{.State.Status}} {{index .Config.Labels "com.docker.compose.project.working_dir"}}' \
  | grep personal-finance-agent | sort -u
```

If the source directory still exists, run its `browser:stack:stop` and `dev:stack:stop`. If it is gone, confirm the project is not a preview someone still uses, then remove its containers and private networks by exact name:

```sh
docker compose --project-name EXACT_PROJECT_NAME down
```

Do not add `--volumes`: databases, statements and conversations live there. Do not use prune commands or name patterns.

### Charts

`HatfieldChatTest` checks that the chart panel shows the chart, that its amounts match the canonical statement, and that the saved chart returns after a reload. Build the pinned official Unovis release without affecting running services with `vendor/bin/castor charts:build --browser`; `browser:stack:up` then deploys it. Charts and PDF reports are in `var/browser-live/browser/charts` for this stack and in `var/charts` for development. The `chart_output` volume is staging only.

### Recorded model answers

Routine tests never call a model or the Decision API. A request without a matching recording fails, and there is no fallback to the network. Recordings are in `tests/Fixtures/providers/`:

| Folder | Answers | Switch for recording |
|---|---|---|
| `jev` | Decision API, for imports | `PROVIDER_CASSETTE_RECORD=1` |
| `local` | Local model, for PDF statements and the open fields of every import | `LOCAL_CASSETTE_RECORD=1` |
| `hatfield` | Local model, for the chat | `LOCAL_CASSETTE_RECORD=1` |

Hatfield calls the model itself. In the browser stack its proxy therefore points to a small server, `tests/Support/model_server.php`, which answers from the recordings. Without one, the reply fails at once, and the log of the `model` service names the missing file. After a failed `test`, that log is also in `var/qa/test/stdout.log`.

`ProviderCassetteHttpClient` chooses the recording by a hash of method, URL, query and body. Symfony AI's own cassettes verify, record and replay. Four values that differ in every run are replaced before matching: UUIDs, today's date in the system prompt, Hatfield's scratch directory, and file times printed by `ls`. Everything else must be the same, including tool results and page images. Recorded answers are never changed, and the model names files by paths with the chat's ID in them. Therefore the chat journey always uses the same ID, and deletes that chat before and after. Replay is immediate, so it does not show how streaming feels with a real model.

To record the chat journey again, start the local model server that the browser stack expects (see `compose.browser.yaml`), then:

```sh
LOCAL_CASSETTE_RECORD=1 vendor/bin/castor browser:stack:up
vendor/bin/castor browser:live:test -- tests/Live/HatfieldChatTest.php
```

1. Read the captures in `var/browser-live/private/provider-cassettes/hatfield`. They may contain only the synthetic demo data: no keys, addresses or home paths.
2. Replace the files in `tests/Fixtures/providers/hatfield` with them. Never edit an answer.
3. Run `vendor/bin/castor test`. It puts the stack back in replay mode.

A capture is never overwritten. Move the capture folder away before recording again. The PDF journey works the same way with `tests/Live/PdfImportTest.php` and the `local` folders. Its recording contains the page images, so it also depends on the Chromium version that prints the PDF.

For the Decision API use `PROVIDER_CASSETTE_RECORD=1`. The existing recordings come from a local decision server; `config/services_test.yaml` sets its `JEV_BASE_URL` and `JEV_MODEL`. Start the stack with `JEV_API_KEY=synthetic` so that no real key is used. Record only with synthetic input and only when authorized. The browser worker does not run the scheduler, so no ECB recording is needed.

## Diagnostics and evidence

Main runs saved tests and QA directly through Castor. Read `var/qa/<task>/result.json` first and inspect bounded diagnostics only when needed. The browser test output is under `var/qa/test-browser/`, with JUnit at `var/qa/test/junit.xml`; live output is under `var/qa/browser-live-test/`. Reports are overwritten on the next run of the same task. Do not run the same task concurrently.

`qa:static` includes Composer validation, read-only style checking, PHPStan, and runtime-complete `symfony lsp:check`. Missing tools or incomplete analysis are failures. See [ADR 0009](docs/adr/0009-castor-and-static-checks.md) and [Mate instructions](mate/AGENT_INSTRUCTIONS.md) for tooling and bounded diagnostics. Do not suppress rules to make the gate pass.

Exploratory browser work uses the configured browser agent and system `playwright-cli`, with a unique session and isolated profile. Obtain permission first for additional ad hoc special-case investigations outside the existing suite, not for routine saved-suite execution or an affected happy-path walkthrough. Close owned contexts on success and failure; never use global cleanup commands or the owner's browser profile.

Keep screenshots, traces, profiles, cookies, reports, and provider data private and out of Git. Use synthetic financial inputs only. Static checks do not establish runtime behavior, and intercepted tests do not establish cross-process integration. Report only what was actually verified.
