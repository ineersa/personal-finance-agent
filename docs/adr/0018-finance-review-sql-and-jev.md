# ADR 0018: Review draft imports and bound SQL analysis and Jev decisions

- Status: Accepted; CSV interpretation, independent finance dimensions and resource-policy references amended by [ADR 0021](0021-fixtures-first-jev-import.md); tenant storage, categories and draft visibility amended by [ADR 0023](0023-per-user-finance-databases.md).
- Amended by [ADR 0041](0041-hatfield-chat.md): history conversion between models is removed; the chat queries through the finance MCP tools.
- Date: 2026-10-29
- Chat history adaptation narrowed to the installed native ChatGPT boundary by [ADR 0030](0030-chatgpt-model-selection.md); extraction remains independent.

## Context

The MVP needs a small finance model, reviewable imports, flexible analysis, and AI-assisted categorization without inventing accounting rules or overstating Jev's extraction capabilities.

## Decision

### Minimal finance model and import workflow

Use one transaction date exactly as supplied by the statement, not separate booking/value dates. A source is a bank account, card, or other financial account instrument, not a merchant. Retain amount strings, currency, credit/debit direction, and category. The legacy Credit/Debit enum is not proof that a credit is income rather than a refund or own-account transfer. Do not introduce complex accounting or inferred tax policy.

Use upload → parsed editable draft → user approval/editing → approved financial records for ordinary analysis. Store drafts and approved rows in one Transaction table with an `isDraft` flag, not separate entities/tables. Under ADR 0023, categories belong to each owner's finance database and are editable by that owner. Validation and tenant isolation remain mandatory; confirmation cannot authorize invalid money or bypass security. No advanced reconciliation, overlapping-statement matching, or automatic deduplication subsystem is required for the MVP. Required message-redelivery idempotency remains unchanged.

### Model-written, bounded read-only SQL

Provide a model-written SQL tool through a separate read-only connection to the trusted owner's finance database, with schema and field semantics supplied in prompts. A direct PHP tool fits this choice; SQL MCP is not selected. This is not restricted to specialized fixed repository queries.

Treat generated SQL as untrusted. Select the tenant database from trusted request/job identity and enforce read-only execution and external database/file-access restrictions outside the prompt. Never expose other users' data or central user/auth/token data. ORM ownership filters and prompted `WHERE` clauses are not cross-user access boundaries. ADR 0023 replaces table allowlisting and approved-only SQL visibility with owner-only authoritative storage. Drafts are readable; instruct the model to use `is_draft = 0` for ordinary analysis unless explicitly asked about drafts. That instruction is not a security boundary.

Bound rows and output. In-process SQL has no hard execution deadline. Do not allow write SQL or generic file/URL/attach/host-access tools. `PRAGMA query_only` alone does not prevent external reads. [ADR 0025](0025-in-process-tenant-sql.md) selects in-process queries and SQLite builtins for the current slice, amending the earlier exact-SQL-money requirement in [ADR 0017](0017-exact-money-and-ecb-reporting.md). Native SQL arithmetic and aggregation may be approximate; canonical storage and application conversion retain their decimal contract. No custom SQL parser is selected.

### LLM row extraction and separate Jev decisions

For PDF, send the original file to the user's connected ChatGPT account using fixed GPT-6 Luna / medium under [ADR 0036](0036-direct-pdf-input.md). Capture the selection in queued work, independently of chat. No selector or fallback. CSV and XLSX use the shared PHP tabular path. Use Jev for categorization and decisions, not arbitrary transaction-field extraction.

Structured output is untrusted: validate complete JSON, row fields, dates, currencies, and monetary decimal strings, not JSON floats, under [ADR 0017](0017-exact-money-and-ecb-reporting.md). Invalid or truncated output must not become approved financial records. Exact DTO/schema, pinned bridge APIs, and runtime compatibility remain implementation details to verify.

Decode the JSON and use Symfony Serializer to denormalize it into extraction DTOs, then validate those DTOs with Symfony Validator. On decoding, denormalization, or validation failure, return concise errors with field paths where available to the same configured model and request a corrected complete response. Keep the original statement in context and instruct the model not to invent missing information. Allow one correction. If attempts are exhausted, report extraction failure rather than accept invalid data. Successful validation produces an editable draft, not automatic approval.

Jev's Choice/Score/Noul primitives remain for categorization/decision tasks, separate from LLM row extraction, and are not binary PDF OCR. Keep Jev credentials server-side, enforce existing shared AI limits/accounting, and disclose applicable personal-description data transfers. An implementation skill may be added later; no Jev skill installation or mandatory runtime plugin is selected here.

### Target-model history conversion

Selectively adapt the existing read-only Hatfield history conversion from:

- `/home/ineersa/projects/agent-core/src/AgentCore/Infrastructure/SymfonyAi/ConversationHistoryConversion.php`.
- `/home/ineersa/projects/agent-core/src/AgentCore/Infrastructure/SymfonyAi/AgentMessageConverter.php`.

Convert at request time for the target model while preserving canonical stored history. Remap tool IDs and handle native reasoning signatures appropriately. Adapt to pinned Symfony AI APIs and generation-local isolation: the reference converter's mutable active message bag must not be copied as shared state across concurrent fibers.

Do not import Hatfield runtime/session/catalog machinery or tests. The simple context handoff selected for late implementation in [ADR 0013](0013-symfony-ai-agent-runtime.md) does not import Hatfield compaction machinery or alter canonical history. Persisted history can reconstruct context for a new attempt; it cannot resume an exact in-flight provider execution.

## Alternatives considered

- Treating debit/credit as a complete accounting classification would infer semantics absent from the statement.
- Prompt-only SQL restrictions would not enforce ownership or read-only access.
- Using Jev decision primitives as arbitrary statement-field extraction would conflate categorization with the separately selected LLM row-extraction step.

## Consequences

- Exact extraction schema/bridge compatibility, SQL safeguards/precision strategy, and target-model conversion compatibility require implementation verification. No tool names, views, routes, public settings UI, or environment-variable names are selected.
- Existing basic failure states, idempotency, short transactions, security/resource bounds, chat retention, and inline charts remain required. Do not create a broader reliability framework as part of this decision.
- No application code, provider integration, SQL tool, runtime skill, or history converter is implemented or validated by this documentation decision.

## References

- [TypeSafe primitives](https://docs.typesafe.ai/primitives).
- [TypeSafe models](https://docs.typesafe.ai/models).
- Inspected Symfony AI reference: `/home/ineersa/projects/ai/src/platform/src/Bridge/TypeSafe/Evaluation.php` and adjacent `Question` classes.
- Legacy read-only reference: `/var/www/finance/src/Enum/TransactionTypeEnum.php` and its Source/Transaction entities.
