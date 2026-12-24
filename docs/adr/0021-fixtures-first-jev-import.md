# ADR 0021: Build the fixtures-first CSV import with Jev decisions

- Status: Accepted
- Date: 2026-11-02
- Supersedes: [ADR 0011](0011-layered-rate-limiting.md); modifies the CSV, finance semantics and resource-policy portions of [ADR 0018](0018-finance-review-sql-and-jev.md).

## Context

The owner selected a functionality-first import demo, realistic synthetic account history, and Jev decisions for CSV interpretation. The previous quota subsystem would delay this slice. Small synthetic API probes showed that row-shaped state preserves the relationships needed for column interpretation; independent column arrays confused debit and credit in a reordered example.

## Decision

### Scope and resource policy

Retain the 10 MiB limit per uploaded file. Defer upload frequency, daily bytes, retained-storage quotas, shared AI submission limits, one-active-generation-per-user admission, pending/global capacity limits and instance AI-budget accounting to later work. This supersedes those requirements wherever earlier accepted ADRs refer to them, including chat and summarization. Existing login throttling remains unchanged. Do not remove implemented authentication protections.

Keep authorization, validation, short database writes, basic processing failure states and message-redelivery idempotency. Parse, call providers and communicate with the broker outside database write transactions. Do not add overlapping-upload deduplication, automatic transfer reconciliation, or a broad broker/recovery framework.

Owner decision of 2026-12-24: refuse a file that was already uploaded, compared by its SHA-256 across all sources of the owner, unless that import failed. `StatementUpload` looks it up before storing a file and before retrying a failed import. The same file cannot belong to two accounts, and a warning is easy to miss. There is no database constraint, so two uploads in the same instant are not covered. Files with different contents for the same period are still not matched.

### PHP facts and Jev judgments

PHP reads CSV records and preserves exact original decimal amounts, dates, currency and direction. PHP first proves from all rows which columns can hold the date, the description and the amounts; Jev selects among those candidates from a bounded sample of complete rows. Missing fields remain missing; trusted source context can supply currency and instrument kind. A model-selected account identifier never authorizes access to a source.

Ask one question about the amount columns: which is money out and which is money in, or neither (2026-12-24, #64). Separate questions let `nvidia/NVIDIA-Nemotron-3.5-Decision-8B-NVFP4` choose the same column for both, which refused a real export without a header. The first row may be a header, so it does not count for the proof when others follow:

- A date column is a valid date in every row. An amount column is a number or empty in every row. A description column has text in every row.
- An amount pair has exactly one of its two columns filled in every row. No pair, date or description refuses the file. The error names the first record that breaks a column most records satisfy.
- The rows of each amount column are inside the question itself, and so is the first row in the header question, because the model answers worse when it has to look rows up. Each amount column has up to 24 sampled rows: with 8, a real export was refused as unclear.
- **An answer below 0.7, or "neither", refuses the file**, because a reversed pair reverses every amount. `CsvParser` still requires exactly one amount per row. Keep both checks.
- A file without a header whose one amount column is always empty is refused. It can be a statement with only debits, or one amount column for everything next to an unused column; the sampled rows cannot tell them apart.

With 254 invented and demo files, none imported a wrong direction or amount. The lowest amounts answer for an imported file was 0.71. Some credit-card files without a header but with an additional text column stay below 0.7 and are refused. The number-format answer has little margin: 0.72 at the lowest for an imported file without a header, with the same limit of 0.7. Real exports were checked too, but other banks may behave differently.

**Known limit:** a file without a header can have one amount column for both directions next to a second one that is filled in only a few rows. It passes the proof, and the model often accepts it, so money in is saved as money out. This happened in 32 of 60 files invented for this shape (29 with 8 sampled rows), with answers up to 0.98. A higher limit would not prevent it, and refusing rarely filled columns would refuse real statements with few credits. The owner compares money in and money out in the drafts before approving them.

Bundle number-format selection from labelled examples and its evidence-sufficiency question into that same mapping request. Parse original amounts with the selected ICU convention, preserving decimal text rather than storing ICU's floating-point result. The user's money locale controls display only, not CSV interpretation. Parse dates and datetimes with PHP's native parser; do not ask Jev for a date format or try a fixed list of date formats.

Classify a statement in one request per 80 rows, separate from column mapping (2026-12-23, #52; previously one request per 8 rows). The local decision server accepts at most 512 questions per request and each row has six. Send the source context and the meaning and recurrence definitions once in the shared state. Put each transaction inside its own questions, and the category descriptions only in the category choice. Listing all transactions once in the shared state was slower and mixed up neighbouring rows in 64-row invented statements: the server rereads the whole state for every choice with more than 20 options, and the catalog has 21 categories. The request is designed for a server that reads the shared state once for many questions; that mode is a server default, not an application setting. The row limit is sized for the local server. With the hosted Jev endpoint, its documented limit of 64k tokens per request is estimated to fit about 50 rows. A longer statement would then fail to import. This was never tested. Lowering `ROWS_PER_REQUEST` avoids it.

Then ask the configured local model about the fields Jev left open (2026-12-24, #53). It gets only the rows with an open category, meaning or recurrence, with the option descriptions:

- **It only fills gaps.** An answer Jev settled never changes. "Unknown" is a valid answer and leaves the field open for the owner. The catalog entry "Uncategorized" is not offered, because it would close the field without an answer.
- **It names the evidence first.** For each row it copies the words that show who or what the money was for and picks an evidence type from a fixed list. PHP ignores rows where that is only a person's name or nothing. The instruction alone was not enough: the model still classified transfers that name only a person.
- **No reasoning.** At `low` effort, 17 rows took more than two minutes and the answers were not more careful.
- **At most 40 rows per request**, one request after another, without retries. With 146 invented rows, each sent twice, 40 gave 89 right and 7 wrong answers, 20 gave 87 and 9, and 100 gave 79 and 11.
- **A failure changes nothing.** After a model, network or format error, the remaining open fields stay open and the import completes. Without a local model there is no request. Transactions and answers are not logged. Other exceptions are not caught, so a missing test recording fails the journey.

On clean descriptions Jev leaves nothing open that has an answer, so this step only helps with abbreviated bank texts. On 146 invented rows of that kind, 48 fields that have an answer were open: 40 were filled correctly, 2 wrongly and 6 stayed open. 32 of these rows were not used to choose the wording: 12 of 14 correct, none wrong. Real bank texts may behave differently, so the owner still reviews every draft.

Use Jev separately for transaction meaning, category and recurrence. Choice always selects an option; pair it with evidence-sufficiency questions and retain unknown/unresolved outcomes. Do not treat probability thresholds tuned on a few examples as established accuracy. Use compatible Symfony AI facilities, keep credentials server-side, and disclose the actual external destination. The initial hosted experiment sent only invented data. Do not log personal financial payloads, despite the upstream development skill's payload-logging suggestion.

[ADR 0036](0036-direct-pdf-input.md) sends PDFs directly to GPT-6 Luna / medium via the user’s ChatGPT connection. XLSX uses local worksheet reading and the shared CSV mapping, parsing and Jev classification path.

### Independent finance dimensions

Transaction meaning is expense, income, refund, own-account transfer, credit-card payment or unknown. Recurrence is recurring bill, subscription/membership, other recurring activity, non-recurring or unknown. Both default to unknown for existing records; migrations must not infer old values. Source currency is optional and instrument kind defaults to other, preserving existing sources.

Use the 21 shared categories defined in `fixtures/category.yaml`. Refunds retain the underlying purchase category where known, rather than becoming income. Recurrence does not imply fixed amounts or monthly frequency, and repeated shopping alone does not prove a recurring bill. These labels are not an accounting or automatic reconciliation system.

Confirmed own-account transfers and credit-card balance payments contribute to neither spending nor income, regardless of category, debit/credit direction, whether a counterpart exists, or whether the two sides cross currencies/months. Do not infer this exclusion merely by netting credits and debits. Unknown meaning remains unresolved and must not be automatically treated as a transfer. Preserve original source, amount and currency; this decision does not match pairs or invent FX rates. Synthetic expected totals report spending debits, refund credits and income credits separately per source/currency, with unresolved counts.

Set the canonical demo user's reporting preference to CAD. Keep the application-wide new-user default USD and the administrator fixture unchanged.

### Canonical synthetic inputs

Prepare 24 fixed completed months, November 2024 through October 2026, for CAD chequing, CAD credit and USD bank accounts. Reserve October 2026 (one file per source) for upload scenarios. The preceding 69 files are historical candidates. Use wholly invented merchants, amounts, identifiers and sequences, preserving bank-export patterns without reversible pseudonymization or personal source rows.

The Castor generator writes CSV inputs and known expected outcomes, not model results. Historical records become canonical Alice fixtures only after processing through the real pipeline and reviewing the outcomes. The completed export replaces owner-demo placeholder examples and retains separate-owner security records. Development and browser scenarios continue to use the same `fixtures/*.yaml`; do not introduce a second test dataset or purging development loader. The one-off export invokes the actual processing handler in isolated storage without broker dispatch; production uploads still produce drafts. See [Testing](../../TESTING.md#reviewed-synthetic-history) for the export boundary, uncertainty review and reproduction commands.

## Alternatives considered

- Building quota accounting now was explicitly deferred by the owner.
- General-purpose LLM CSV extraction is unnecessary when PHP can retain facts and Jev can select roles.
- Folding recurrence into meaning would conflate expenses, income and transfer patterns.
- Presenting generated expected labels as processed historical transactions would conceal an unverified integration.

## Consequences

Provider charges, storage growth and concurrent work are not application-budgeted in this MVP slice. Operators must supervise use until deferred controls are implemented. This trade-off is explicit, not an assurance of bounded resource use.

The processed corpus enables evaluation of refunds, transfers, recurring bills, annual subscriptions, variable utilities and ambiguous references. It does not establish general CSV accuracy. The reviewed export retains unresolved meaning/category as drafts and does not overwrite uncertain recurrence with generated expectations. Saved browser scenarios remain required for runtime upload, worker and private live-update verification; fixture loading alone does not prove those integrations.
