# Architecture decision records

ADRs record significant technical decisions, their context, and their consequences. An accepted decision describes the intended direction; it does not mean the decision has been implemented or validated.

## Decisions

| ADR | Status | Decision |
|---|---|---|
| [0001](0001-application-stack.md) | Accepted | Use Symfony 8.2, Symfony AI 1.0 beta, and EasyAdmin. |
| [0002](0002-project-foundation.md) | Accepted | Adapt selected parts of the existing projects without importing their full setup. |
| [0003](0003-shared-sqlite-database.md) | Superseded by 0023 | Original shared SQLite application database with centralized ownership enforcement. |
| [0004](0004-sqlite-queue.md) | Accepted | Use sqlite-queue through Symfony Messenger with separate broker storage. |
| [0005](0005-mercure-streaming.md) | Accepted | Deliver worker-generated streamed responses through private Mercure subscriptions. |
| [0006](0006-assetmapper-and-symfony-ux.md) | Accepted | Use AssetMapper and Symfony UX without Encore or a mandatory Node.js toolchain. |
| [0007](0007-structured-monolog-logging.md) | Accepted | Use structured, correlated Monolog logs without raw financial or model payloads. |
| [0008](0008-mate-development-tools.md) | Accepted | Use Mate with the official Symfony and Monolog extensions for development diagnostics. |
| [0009](0009-castor-and-static-checks.md) | Accepted | Use Castor with concise reports, PHPStan strict rules, and mandatory Symfony LSP checks. |
| [0010](0010-playwright-only-testing.md) | Accepted | Test application behavior only through Playwright, using visible browsers and agent-operated verification. |
| [0011](0011-layered-rate-limiting.md) | Superseded by 0021 | Original per-user limits, upload quotas and shared AI budgets; implementation deferred. |
| [0012](0012-configurable-ai-providers.md) | Superseded by 0030, 0036 and 0041 | Original multi-provider selection. |
| [0013](0013-symfony-ai-agent-runtime.md) | Superseded by 0032 and 0041 | Original Symfony AI agent loop, native worker pool and context handoff. |
| [0014](0014-inline-chat-and-antv-charts.md) | Superseded by 0026 | Display chart images inline in chat using a Docker-hosted AntV MCP server and its documented free hosted renderer; remove the separate artifact workspace. |
| [0015](0015-sqlite-conversation-history.md) | Superseded by 0029 | Original temporary/saved retention and queued/running protection. |
| [0016](0016-local-markitdown-conversion.md) | Superseded by 0036 | Original local PDF conversion and tabular XLSX decision. |
| [0017](0017-exact-money-and-ecb-reporting.md) | Accepted | Preserve exact decimal money and present one configurable reporting currency using ECB reference rates. |
| [0018](0018-finance-review-sql-and-jev.md) | Accepted; amended by 0041 | Approve editable drafts before analysis; use bounded owner-scoped SQL, Jev decision tasks, and isolated target-model history conversion. |
| [0019](0019-worktree-development-routing.md) | Accepted | Route checkout-scoped development and live-browser stacks through a shared loopback Caddy proxy. |
| [0020](0020-private-statement-storage.md) | Accepted | Store private statement bytes through local Flysystem storage and owner-authorized application downloads. |
| [0021](0021-fixtures-first-jev-import.md) | Accepted | Prepare synthetic monthly inputs, use Jev for CSV decisions, separate meaning/recurrence and defer quotas beyond the 10 MiB file limit. |
| [0022](0022-local-chatgpt-connection.md) | Superseded by 0041 | Connect ChatGPT per Finance user through a local loopback callback with package-managed private credential files before chat generation. |
| [0023](0023-per-user-finance-databases.md) | Accepted | Keep identity central and authoritative finance data in per-user SQLite databases; categories are tenant-local, rates ECB-maintained, and SQL may see drafts. |
| [0024](0024-basic-chatgpt-worker-chat.md) | Superseded by 0041 | Start multi-turn ChatGPT chat through Agent, Messenger and private Turbo streams, with native signed history and an editable prompt. |
| [0025](0025-in-process-tenant-sql.md) | Accepted; amended by 0041 | Run read-only tenant SQL in-process with result limits and approximate SQLite monetary results. |
| [0026](0026-local-unovis-charts.md) | Accepted; amended by 0041 | Generate local interactive Unovis HTML, retain privately and serve through restricted sandboxed iframes. |
| [0027](0027-owned-chat-history-controls.md) | Superseded by 0029 | Original custom history adapter, duplicate readable projection and generation recovery metadata. |
| [0028](0028-native-chat-search.md) | Superseded by 0041 | Search owned readable chat text with native SQLite FTS5 and an explicitly approved SQLite-specific migration exception. |
| [0029](0029-native-chat-store.md) | Superseded by 0041 | Direct native Doctrine message store, linked finance metadata, native delivery and no custom recovery or parallel transcript. |
| [0030](0030-chatgpt-model-selection.md) | Superseded by 0041 | ChatGPT-only per-turn model/reasoning selection and request-only native history compatibility. |
| [0031](0031-local-demo-packaging.md) | Accepted; amended by 0041 | Complete local production-mode demo with a narrow Bash installer, canonical one-off Alice provisioning and persistent private storage. |
| [0032](0032-revolt-amp-worker-runtime.md) | Accepted; amended by 0041 | One Amp/Revolt consumer replaces native worker contexts. Its temporary agent tool executor is removed. |
| [0033](0033-chat-feedback-and-chart-panel.md) | Accepted; amended by 0041 | Continuous transient chat feedback, separate activity/answer regions and a responsive dark chart panel, using official Unovis without a generic artifact subsystem. |
| [0034](0034-chat-stop-mailbox.md) | Superseded by 0041 | Native Stop through a shared Doctrine-backed cancellation mailbox and bounded reload control presence, without a parallel transcript or retry engine. |
| [0036](0036-direct-pdf-input.md) | Accepted; amended by 0041 | Read CSV and XLSX locally; originally sent PDFs to ChatGPT. |
| [0037](0037-finance-mcp.md) | Accepted; amended by 0041 | Local single-owner HTTP MCP finance tools and Hatfield workflow. |
| [0038](0038-permanent-lan-install.md) | Accepted; amended by 0041 | Permanent single-owner installation on a trusted LAN. |
| [0039](0039-local-model.md) | Accepted; amended by 0041 | A local model reads PDF statements from page images. |
| [0040](0040-hatfield-chat-trial.md) | Superseded by 0041 | A second chat page answered by Hatfield over ACP with only the finance tools; Hatfield owns the conversation. |
| [0041](0041-hatfield-chat.md) | Accepted | One chat, answered by Hatfield in its own isolated container with bash and Python; ChatGPT is removed. |
| [0042](0042-owner-rules.md) | Accepted | Rules of the owner, saved on purpose and applied to imports by the local model. |
| [0043](0043-daily-backups.md) | Accepted | One verified archive a day to a private Google Cloud Storage bucket, without credentials in it. |

## Recording decisions

Create an ADR when a choice affects architecture, data integrity, security, deployment, or the development workflow enough that future contributors need its rationale.

Use the next sequential number and a descriptive filename. Include these sections:

- Status and decision date.
- Context: the requirement or constraint behind the choice.
- Decision: what was agreed and its boundaries.
- Alternatives considered: options actually discussed.
- Consequences: benefits, costs, risks, and unresolved details.

Use `Proposed` for choices awaiting agreement and `Accepted` for agreed choices. When replacing an accepted decision, add a new ADR, mark the old one `Superseded`, and link the records in both directions. Preserve the old rationale.

Keep product requirements in [SPEC.md](../../SPEC.md). Record concrete dependency resolutions in Composer configuration and the lockfile when the application is bootstrapped; do not maintain every package update as an ADR.
