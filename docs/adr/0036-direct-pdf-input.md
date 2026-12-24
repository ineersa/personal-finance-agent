# ADR 0036: Send PDFs directly to ChatGPT and parse spreadsheets locally

- Status: Accepted
- Amended by [ADR 0041](0041-hatfield-chat.md): no PDF is sent to ChatGPT; page images go to the local model only, and nothing asks for consent. The spreadsheet decision remains.
- Amended by [0039](0039-local-model.md) for local inference.
- Date: 2026-12-22
- Supersedes [ADR 0016](0016-local-markitdown-conversion.md) and amends the extraction choices in [0012](0012-configurable-ai-providers.md), [0018](0018-finance-review-sql-and-jev.md) and [0021](0021-fixtures-first-jev-import.md).

## Context

Converting a statement to text first can lose the layout that relates dates, descriptions and amounts. The owner chose direct PDF input instead of a local conversion service. Spreadsheets already contain structured cells.

## Decision

After explicit consent, the worker verifies the owner's stored file size and SHA-256. For PDF it sends the **entire original file** inline as a Symfony AI `Document` with a neutral filename, source currency and instrument kind through the owner's ChatGPT connection. Fix GPT-6 Luna with medium reasoning in code and capture both in the queued message. Do not use chat settings, history, tools, a provider selector or fallback.

Request structured JSON and validate locally under ADR 0018. For invalid output allow one complete correction on the same model with the original PDF and a value-free diagnostic. Keep Jev classification separate and require review before approval.

Carry forward local XLSX reading with OpenSpout: each non-empty worksheet is one table of values with separate debit and credit columns. Share CSV's Jev column mapping, exact PHP parsing and Jev classification. Neither format needs ChatGPT. No legacy XLS, formula evaluation or custom OCR.

## Consequences

PDF contents beyond transaction rows leave this installation. The ChatGPT bridge compresses JSON with ext-zstd; the 10 MiB upload limit does not guarantee provider acceptance. PDFs over about 1 MB may fail. Do not split or alter them silently. Scanned statements and complex layouts are not guaranteed. Schema validity is not proof of row accuracy.
