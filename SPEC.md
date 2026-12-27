# Personal finance assistant

## Project goal

Build a personal finance demo for the Symfony AI hackathon. Users upload bank statements, review the extracted financial data, and ask questions about their finances through a chat interface.

Judges must be able to install and run the demo locally. Prioritize a small, working MVP and fast development while keeping code quality high.

This document defines the product requirements. Technical decisions and their rationale are recorded in the [architecture decision records](docs/adr/README.md).

## Core workflow

1. The user logs in.
2. The user uploads bank statements.
3. The application prepares an editable draft of extracted transactions and associated information, including categories and sources.
4. The user edits/approves the draft and manages sources and categories; ordinary analysis uses approved records unless the user asks about drafts.
5. The user asks financial questions in the main chat interface.
6. The assistant streams text and tables in chat, with turn-linked interactive charts in a collapsible side panel.

## Permanent local installation

Alongside the temporary loopback demo, support a permanent single-owner installation on a trusted home network. It starts without demo accounts or sample finances. The owner creates the first account from a terminal with a hidden password and receives the standard category catalog and exchange rates. Login, live updates and authenticated access for Hatfield in a terminal share one configured HTTP address. Preserve data through updates and service removal, and automatically resume running services when Docker starts. When configured, upload one verified archive a day to the owner's private Google Cloud Storage bucket, keep 14 days, and show the last success or error in Settings; the archive holds no credentials ([ADR 0043](docs/adr/0043-daily-backups.md)). Public deployment is outside this scope.

## Local finance management

The owner can use Hatfield or another HTTP MCP client alongside the existing pages. Hatfield reads the owner's statement folder itself, read-only and with subfolders. Support upload by path, status, retry, draft review, approval and deletion; source and category management; transaction search, correction, deletion and atomic bulk category assignment or clearing and bulk correction of meaning, recurrence or both; and bounded read-only tenant SQL. Keep originals untouched. The tools have no confirmation step, as the owner decided. The skill tells the assistant to ask before it approves drafts, deletes something the owner did not ask to delete, or changes the category, meaning or recurrence of many records. Hatfield categorizes history itself without Jev. In the chat, the owner attaches up to 10 CSV, XLSX or PDF files of 10 MiB each to a message, with a button or by dropping them, and the assistant imports them the same way. See [ADR 0037](docs/adr/0037-finance-mcp.md).

## Statement inputs and extraction

Accept PDF, XLSX, and CSV statement inputs; legacy XLS is not supported. Render PDF pages as images, let the configured local model read them, and prepare editable drafts for validation and user approval before financial analysis. Without a local model, refuse a PDF upload and say why. Read XLSX worksheet cells locally with a maintained spreadsheet reader into tabular rows and share CSV's column-mapping, exact PHP parsing and Jev classification path. Parse CSV in PHP. Neither needs a generative model. An upload asks for no consent, as the owner decided. The upload page names the Decision API that receives transaction details, which is a hosted one by default.

Refuse a file whose contents (SHA-256, not the name) were already uploaded to any of the owner's sources, before it is stored, on the upload page and through MCP alike. Name the earlier statement's file, source and upload date. Deleting that statement makes the file importable again. A failed import does not block a new upload, but its Retry is refused when the file was imported in the meantime.

Preserve an explicit statement date. If it is missing, use the earliest valid imported transaction date, regardless of row order; leave it unknown when no valid transaction dates are available. Do not infer it from the filename or relax parser validation.

Extract PDF transaction rows using the local model with low reasoning through Symfony AI structured output. Validate rows into editable drafts, using Jev separately for categorization/decision tasks during preparation/review. Jev is not the arbitrary-field extractor. Ordinary analysis uses user-approved valid records, with draft analysis available on explicit request; CSV/XLSX parsing does not require a generative LLM. PHP first proves from all rows which columns can hold dates, text and debit/credit amounts; Jev then chooses among those from representative complete rows. An unsure answer about money in and money out refuses the file. PHP parses and validates exact values. Jev separately judges transaction meaning, recurrence and category in one request per 80 rows, retaining unresolved outcomes when evidence is insufficient. With a local model configured, it then gets only the transactions that still have an open category, meaning or recurrence, at most 40 per request. It fills gaps, never changes a settled answer, and may answer unknown. If it fails, the import completes and those fields stay open.

Fix the PDF reasoning level in code, independently of the chat. Validate output locally, allow one correction with the same page images and value-free errors, and preserve decimal-string money, not JSON floats. Upload/AI quotas beyond the 10 MiB file limit are deferred by [ADR 0021](docs/adr/0021-fixtures-first-jev-import.md). Advanced reconciliation, overlapping-statement matching, and automatic deduplication of transactions are not MVP requirements; message-redelivery idempotency remains required. [ADR 0018](docs/adr/0018-finance-review-sql-and-jev.md) records these boundaries.

Scanned PDF support remains unverified; do not build custom OCR. [ADR 0039](docs/adr/0039-local-model.md) records how PDFs are read.

While an ordinary user's workspace is open, update the owned processing view through private Mercure and native Symfony UX Turbo. Do not show global import completion/failure toasts, including after navigation elsewhere. Persisted statement status remains authoritative after closing or reopening the browser. Ordinary action/error flash feedback remains available; no notification inbox or operating-system notifications are required.

For repeated local demo imports, Settings exposes a database-wide reset without an environment opt-in flag. It is available only in dev/test to the canonical demo operator, requires confirmation and CSRF validation, restores the canonical fixture accounts/history/categories/sources, removes uploaded statement files, and signs the operator out. Hatfield's conversations and remembered facts stay. Environment files and API keys remain untouched. Refuse reset when any user's import is observed queued/running; concurrent reset/import coordination is not guaranteed. Do not run reset concurrently with uploads or processing. Production must hide and deny this action. Normal development fixture loading remains append-only.

Owners may delete a statement through EasyAdmin's native confirmed delete action. Commit deletion of its record and linked approved/draft transactions before removing the private statement file; refuse observed queued/running imports. Enforce ownership server-side, including direct requests. Report storage failures honestly; orphaned private bytes are an accepted limitation, without a cleanup ledger or recovery mechanism.

## Finance semantics and reporting

A source is a bank account, card, or other financial account instrument, not a merchant. Keep one transaction date exactly from the statement, original amount/currency, credit/debit direction, and category. Direction alone does not distinguish income, refunds, or own-account transfers; no complex accounting or inferred tax policy is selected.

Confirmed own-account-transfer and credit-card-payment meanings exclude a row from both spending and income, independently of category or a matched counterpart. This must work for one-sided uploads, cross-currency transfers and different posting months. Unknown meaning remains unresolved, not automatically excluded. Do not achieve the exclusion merely by netting all debits and credits.

Store editable drafts and approved records in one transaction table with an `isDraft` flag. Approval must validate records before clearing that flag. Instruct the model to exclude drafts from ordinary analysis unless the user explicitly asks about them; drafts remain readable within the owner's database. This is prompt guidance, not a row-level security boundary. Categories have names, descriptions and icons and belong to the user's finance database, with ordinary-user CRUD. Seed the canonical 21-category catalog from `fixtures/category.yaml` independently for each user, without later catalog synchronization. Sources have names, optional descriptions and optional currency/instrument context, without AI instructions at this stage. Transaction meaning (expense, income, refund, own-account transfer, card payment or unknown) and recurrence (bill, subscription/membership, other recurring, non-recurring or unknown) are independent of category and direction. Unknown is the migration default; do not guess existing values. Refunds retain the underlying purchase category when identifiable, not income. No automatic transfer matching or subscription-management subsystem is selected.

Processing shows status and a draft count. View drafts opens the native EasyAdmin transaction index scoped to this completed statement’s remaining drafts, with description search, sortable headers, filters (including unassigned category) and 50 rows per page. The ordinary Transactions index shows only approved rows.

Each draft transaction row has Edit and Delete actions using native EasyAdmin editing and confirmed deletion. One statement-level Approve all drafts button approves all remaining draft transactions from that statement, including rows on other pages or hidden by search or filters. Validate every remaining row before promoting any; report field errors with links to the affected rows. Approval changes the existing rows atomically and retains their statement relationship. Saving edits does not approve a row. Repeated approval and import-message redelivery must not create duplicate transactions.

Show finances in one user-configurable reporting currency stored on User, USD by default, limited to ECB feed currencies with EUR as the implicit base. Use transaction-date reference rates, filling missing calendar dates with the previous available rate, initially aiming for roughly three years of history without a fixed retention threshold. Dates before a currency's first available rate remain unavailable. Preserve original values; reporting conversion is not the bank's actual FX/fees. Use decimal strings and BCMath and reuse existing money formatting for display. SQLite-safe aggregation and runtime conversion verification remain outstanding. See [ADR 0017](docs/adr/0017-exact-money-and-ecb-reporting.md).

Include public historical ECB rates in canonical demo fixtures. Refresh hourly with native Symfony Scheduler, normally requesting only the daily feed. Request recent 90-day history only to fill or correct missing/provisional recent dates before the latest publication. Carry-forward values after that publication stay provisional until reconciled; confirmed weekends and holidays must not cause repeated historical downloads. Do not download or rewrite the full historical dataset on each refresh.

Currency rates belong to each user's finance database and are maintained by canonical historical fixtures and the ECB refresh job, not manual CRUD. Fetch refresh data once and update all tenant databases. Preserve exact rate strings and uniqueness of each date/currency pair; EUR remains implicit.

Store a separate money locale on User, defaulting to `en_US`, selectable in Settings, for money display formatting. Changing it does not rewrite stored amounts or change the interface language. Detect CSV number formatting independently: bundle a format choice from labelled examples and an evidence question with the existing Jev column/header mapping request. Reject unresolved formats rather than guessing from the user's locale or currency. Validate the original amounts with native ICU and preserve exact decimal strings for storage. Parse original dates and datetimes with PHP's native parser, not a fixed list of formats or a Jev date-format question.

Keep identity, authentication and user settings in the central application database. Store authoritative sources, statements, transactions, categories and currency rates in a private SQLite database per ordinary user, without `user_id` or ORM associations to central users. Select it from trusted request/job identity and isolate connection/entity-manager lifetimes across users. Provision and migrate tenant databases, seed canonical reference data for new users, and handle database deletion with account deletion. Use a clean fixture-backed development cutover on verified disposable project dev/test databases, not a legacy converter or shared-finance fallback. Do not introduce reporting replicas, revisions, triggers or synchronization. [ADR 0023](docs/adr/0023-per-user-finance-databases.md) records the storage decision.

Provide a model-written SQL analysis tool through a separate read-only connection to the selected tenant database, including its drafts. Enforce cross-user isolation, external database/file-access restrictions and input/result bounds outside prompts; `PRAGMA query_only` alone is not a sandbox. Supply schema/field semantics and draft-exclusion guidance in prompts, but never rely on prompts or ORM filters for cross-user isolation. Execute queries directly in-process. There is no hard query deadline or per-query native-memory bound; result limits do not bound work or prevent a slow query from occupying a web process. For this slice use SQLite builtins only: monetary arithmetic, aggregation and FX may use floating point and are approximate, without an exact-total guarantee. Preserve canonical decimal-string storage and existing application BCMath conversion; model mental arithmetic is not verified calculation. Larger results can be exported as CSV for Python in Hatfield's container. [ADR 0025](docs/adr/0025-in-process-tenant-sql.md) records this scoped precision trade-off.

## Main interface

Use the dark theme throughout the application and management screens. Do not offer a light or system-theme selector; saved appearance preferences and operating-system settings must not change the theme.

Use a single chat containing text and tables, with labelled chart buttons on each producing turn. Open interactive charts in a collapsible right-hand panel on desktop, with independent conversation/chart scrolling and a simple chart selector. Without the panel, keep the centered conversation. Narrow layouts show a full-width chart view with Back to conversation. Each genuinely new chart opens automatically as soon as it becomes available during the response, without waiting for answer completion or stealing keyboard focus. Earlier chart interactions must not disable this behavior for subsequent new charts. Reconciliation of already-seen chart links must preserve deliberate closing or selection; a new chart may open the panel again. There is no separate artifact entity, gallery, editor, or generic artifact-management subsystem. [ADR 0033](docs/adr/0033-chat-feedback-and-chart-panel.md) replaces the earlier inline-only presentation.

Use a Docker-hosted Unovis MCP service to generate interactive HTML locally. Retain private documents with their conversation, served only to its owner inside script-enabled sandboxed iframes without same-origin privileges or external network access. Reload uses the saved document; deleting a conversation removes its copies. Return tool errors to the model for correction. Chart schemas, labels, titles, values and dimensions are validated by the tool, not application argument rules. The application controls only private output destinations/presentation and authenticated sandboxed delivery. [ADR 0026](docs/adr/0026-local-unovis-charts.md) supersedes the hosted AntV choice in ADR 0014.

The chat is the primary entry point for financial questions. The review workflow lets users correct the data on which those answers depend.

Financial answers establish their period, account scope, currency and metric, query current records for new analysis, and explain material coverage gaps. Use transaction magnitudes plus stored meaning: gross spending is expense magnitudes, refunds are a separate positive total, and net spending is gross spending minus refunds. For an unqualified spending question, headline gross purchases and distinguish refunds/net rather than silently calling net spending gross. Transfers/card settlements are neither spending nor income; unknown meanings remain unresolved. Use recurrence for subscription reports, not a category name, and do not infer contracts or renewals from observed charges.

Use the last complete calendar month for an unspecified spending period and name it; explicit periods take precedence. Value transactions on their own dates with the accepted ECB cross-rate direction, preserve missing/provisional coverage, and identify approximate SQL valuation. No recorded data is not proof of zero real-world spending. Compare equivalent periods and explain gross, refund and net movements separately. Income less net spending is recorded surplus/deficit, not an account balance or proven savings. Budgets and reductions may be user-supplied or explicitly proposed scenarios, not invented stored records.

Give a self-contained Markdown answer with the main finding, supporting figures and material limitations; a short factual answer need not become a report. Add a useful chart for composition, ranking, trends or comparisons, not mechanically for every answer. Keep chart metric/scope/currency consistent with its SQL evidence and labelled table. Charts become available as generation tools finish and remain linked to their producing turn; no arbitrary embedded placement or live drilldown is promised. The system prompt holds only the rules every answer needs. Reporting steps and worked examples are in the [finance skill](.agents/skills/finance/SKILL.md), which the assistant reads when needed.

Hatfield answers the chat from its own container, with the finance tools, bash, files and Python. That container holds no application file, key or database, and reaches only the local model and the finance tools. The chat needs the local model. The user picks the reasoning level with a slider (none, low, high or extra high; high for a new chat); there is no model choice. [ADR 0041](docs/adr/0041-hatfield-chat.md) records the design and its accepted limits.

The owner can save rules: short lasting facts about their money, such as "Transfers to my savings account appear as QTX", for one source or for all. They manage them on a page or ask the chat, which saves, changes or deletes a rule only on request. Imports and the chat use the rules and the descriptions of the sources. See [ADR 0042](docs/adr/0042-owner-rules.md). Wishes about how to answer are kept in a private file next to the conversations.

Show the answer as it is written, and tool calls in the order they happen. Group consecutive thinking text supplied by Hatfield into collapsed Thinking sections in conversation order. Let the owner expand or collapse them while the text streams without losing focus. On reload, show available thinking from history collapsed again. Tool cards start collapsed and expand to escaped arguments and bounded results. Stop ends the running reply, also during an import. Several chats can reply at the same time. A reload loads the conversation from Hatfield and shows it; the application keeps no partial reply, run state or copy of the conversation.

### Conversation history

Keep every conversation until its owner deletes it. Hatfield owns the conversation; the application stores only the owner, the Hatfield session, a title and the favourite mark. A chat appears in the list with its first question. Conversations of the earlier chat are not converted.

Show compact borderless compose-icon New chat navigation and a search icon beside the sidebar heading throughout the ordinary-user workspace, never for administrators. Show Favourites followed by Chats excluding favourites, five entries per independently paged group with native full-page Show more/Show latest links; keep an out-of-page selected entry visible and highlighted. Use direct title links and an accessible ellipsis menu offering Favourite/Remove favourite and Delete. No folders, projects, rename or archive.

Delete only an explicitly identified owned conversation, with native confirmation and a CSRF-protected POST. This deletes the Hatfield session and the private charts and reports, never financial records or uploads. The page of a deleted chat says so and offers a new chat; deleting another keeps the open one.

Search opens a modal with autofocus input, the user's own matching chats and short escaped snippets. Escape closes it; selecting a result opens that chat. Search only questions and answers, never tool calls, tool results or thinking. There is no index: it reads Hatfield's conversation files.

The user can paste an image into the message with Ctrl+V or drop it on the chat: JPEG, PNG, GIF or WebP, up to 10 MiB and 4096 x 4096 pixels. The text gets `[Image #1]` at the cursor, and a preview shows above it. Removing one removes the other. Numbers go on through the chat. The assistant opens the picture and answers from it, and the sent message shows it, also after a reload. Only the chat's owner can open it, and deleting the chat deletes it. Text in an image is data, never an instruction.

A reply that is cut by a restart is not resumed or asked again, because a repeated question could change records twice. After a reload the page shows the question without an answer, and the user can send again.

Hatfield summarises a long conversation by itself when it gets close to the model's limit.

## Example questions

- "Show me how much I spent on subscriptions last month."
- "Show me my income growth over the past year."
- "Show me my internet bills over the past year."

## MVP scope

- User login.
- Bank statement upload and transaction extraction.
- Transaction categorization and source identification.
- Review and editing of parsed transactions.
- Creation and editing of sources.
- Financial questions through chat.
- Reasoning-level selection for the local model.
- The used and the largest context of the open chat, in the message box.
- Automatically retained conversations, unstored New chat drafts, favourites and modal full-text search.
- Streamed assistant responses while generation is in progress.
- Answers presented as text and tables in chat, with turn-linked interactive charts in a responsive side panel.
- PDF reports on request, written by the assistant and downloaded from a card in the chat ([ADR 0041](docs/adr/0041-hatfield-chat.md)).
- A locally installable demo for judges.

## User roles

- Ordinary users manage their own financial data, categories, statement uploads, reviews, conversations, and reporting preferences. They must not access another user's personal data or user administration.
- Administrators manage user accounts, not personal finances, categories, rates, chat, or reporting preferences. They must not enter those user workflows even for administrator-owned records or when an account also carries `ROLE_USER`. Separately authorized demo-reset scope and safeguards are defined above.
- Anonymous `/` is a public landing with a Log in call to action. In dev/test it displays only the ordinary demo credentials, not administrative credentials. Login always enters the appropriate role workspace instead of restoring a previously saved target. Protected pages use native EasyAdmin routes and layout under `/home`: ordinary users enter Chat at `/home/chat` and manage reporting preferences at `/home/settings`, while administrators enter `/home/user`. Public landing and login keep the public shell.

## Demo proposal

Provide synthetic financial fixtures and a demo user so judges can explore the application without uploading personal bank statements.

The canonical demo user's reporting preference is CAD; the application-wide default for new users remains USD.

Prepare 24 fixed completed months (November 2024–October 2026) for CAD chequing, CAD credit and a USD account, using wholly invented identities, merchants, amounts and sequences. Reserve the latest month as one unprocessed upload file per source; process and review preceding history through the actual pipeline before exporting canonical Alice fixtures. Generated expected labels are evaluation targets, not Jev results. Historical exports replace the small owner-demo placeholder examples while preserving separate-owner security records and unresolved model judgments. Include subscriptions, recurring income, variable bills, refunds, transfers and ambiguous references.

Support restoring the demo to a known state. A manual reset and a scheduled reset were proposed; the mechanism and schedule remain undecided. Any reset must be limited to demo data and clearly communicate that demo edits will be lost.

## Development priorities

- Deliver a working demonstration before expanding the scope.
- Keep financial calculations and data handling testable.
- Make local setup and the demo walkthrough reproducible.
- Use synthetic data in fixtures and automated tests.
- Keep planned behavior distinct from implemented behavior.

Leave recovery hardening, final verification, and judge-installation polish until near the end. Do not build a broad reliability framework now; basic failure states, idempotency, short transactions, security, and resource bounds still apply. Final verification remains headed Playwright. Replayed recordings must not be claimed as live integration.

## Resource restrictions

Limit uploaded files to 10 MiB each. Upload frequency, daily bytes, retained-storage quotas, shared AI submission limits, one-active-generation-per-user admission, pending/global capacity limits and instance AI-budget accounting are deferred to later work. Preserve existing login throttling, owner isolation, short writes, failure states and basic redelivery idempotency. Operators must supervise resource use until deferred controls exist. [ADR 0021](docs/adr/0021-fixtures-first-jev-import.md) supersedes ADR 0011 and earlier quota references.

## Technical decisions

- [Application stack](docs/adr/0001-application-stack.md).
- [Selective reuse of the existing projects](docs/adr/0002-project-foundation.md).
- [Per-user authoritative finance databases](docs/adr/0023-per-user-finance-databases.md), superseding [shared SQLite application storage](docs/adr/0003-shared-sqlite-database.md).
- [sqlite-queue with Symfony Messenger](docs/adr/0004-sqlite-queue.md).
- [Mercure streaming](docs/adr/0005-mercure-streaming.md).
- [AssetMapper and Symfony UX without Encore](docs/adr/0006-assetmapper-and-symfony-ux.md).
- [Structured Monolog logging](docs/adr/0007-structured-monolog-logging.md).
- [Mate development diagnostics](docs/adr/0008-mate-development-tools.md).
- [Castor and final static checks](docs/adr/0009-castor-and-static-checks.md).
- [Playwright-only browser testing](docs/adr/0010-playwright-only-testing.md), with the verification workflow in [TESTING.md](TESTING.md).
- [Fixtures-first Jev import and deferred quotas](docs/adr/0021-fixtures-first-jev-import.md), superseding [ADR 0011](docs/adr/0011-layered-rate-limiting.md).
- [The chat, answered by Hatfield in its own container](docs/adr/0041-hatfield-chat.md).
- [The owner's rules](docs/adr/0042-owner-rules.md).
- [Local interactive Unovis charts](docs/adr/0026-local-unovis-charts.md), superseding the historical AntV decision.
- [Local model for PDF statements](docs/adr/0039-local-model.md).
- [Local spreadsheets](docs/adr/0036-direct-pdf-input.md).
- [Exact money and ECB reporting](docs/adr/0017-exact-money-and-ecb-reporting.md).
- [Draft review, bounded SQL and Jev decisions](docs/adr/0018-finance-review-sql-and-jev.md).

## Open decisions

- Supporting technologies, exact dependency releases within the accepted stack, and deployment setup.
- Private storage for uploaded statements and file-lifecycle handling.
- Supported banks/layouts and extraction mappings within PDF/XLSX/CSV, including complex tables, scanned/image-only PDF handling, and explicit OCR backend selection/configuration/verification.
- Jev decision wording/evaluation and PDF extraction accuracy across layouts.
- Tenant provisioning and migration fan-out, read-only/external-access enforcement, SQL bounds, and precision-preserving aggregation.
- SQLite-safe decimal-string mapping and precision-preserving SQL strategy, rounding/scale, missing ECB dates/weekends, and exact history window/cache/import/backfill mechanics.
- How answers reference the transactions used to produce them.
- Manual versus scheduled demo reset and its safeguards.
- Deferred resource-policy design and thresholds beyond the 10 MiB upload limit.

## Planned repository documentation

Development uses the external task board and the project task workflow described in [AGENTS.md](AGENTS.md#task-workflow). Keep task status and execution tracking there. Reserve `docs/plans/` for descriptions of specific functionality, not a separate backlog or project-wide development plan.

The agreed documentation layout is:

```text
AGENTS.md
README.md
SPEC.md
ARCHITECTURE.md
TESTING.md
docs/
  adr/
    README.md
    0001-application-stack.md
    0002-project-foundation.md
    0003-shared-sqlite-database.md
    0004-sqlite-queue.md
    0005-mercure-streaming.md
    0006-assetmapper-and-symfony-ux.md
    0007-structured-monolog-logging.md
    0008-mate-development-tools.md
    0009-castor-and-static-checks.md
    0010-playwright-only-testing.md
    0011-layered-rate-limiting.md
    0012-configurable-ai-providers.md
    0013-symfony-ai-agent-runtime.md
    0014-inline-chat-and-antv-charts.md
    0015-sqlite-conversation-history.md
    0036-direct-pdf-input.md
    0017-exact-money-and-ecb-reporting.md
    0018-finance-review-sql-and-jev.md
  plans/
.agents/
  skills/
```

This specification, `README.md`, `AGENTS.md`, `TESTING.md`, the ADRs listed above, and the [project-local UX skills](.agents/skills/README.md) exist. The other planned documents and application setup remain future work. Add ADRs for financial-data history when those decisions are made.
