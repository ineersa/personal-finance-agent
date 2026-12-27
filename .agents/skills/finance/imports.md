# Imports, drafts and categories

A statement deletion removes its private copy and all linked transactions, not the inbox file.

## Import

1. Find the file in the statement folder. In a terminal on the owner's computer, that is the folder in `FINANCE_STATEMENTS_DIR` (development) or `FINANCE_PROD_INBOX` (permanent installation); ask when you do not know it, and upload by the path below it. It is new when no row of `statement` has its `sha256sum`; if that import failed, retry the statement instead. List sources; the folder's name often tells the account. Confirm the file, account or card, currency and instrument kind. Create or correct the source if needed.
2. Upload by path, not contents. For a file attached to a message, that is the full path in its reference. Being asked to import a file is enough: do not ask again. The upload returns when the import has ended. If it failed, report the error as it is and ask before retrying. A CSV or XLSX without a header row is supported: never blame a missing header, or ask for another export because of it. Don't upload a second copy.
3. If the status is still queued or running after that, tell the owner and check it when they ask next, never by waiting in bash.
4. Get that statement's drafts with `search_transactions`, following every truncated page. Look up earlier records, such as the purchase of a refund, with `read_sql`. Show drafts and flag uncertain dates, amounts, direction, category, meaning and recurrence. Apply agreed corrections, then show the revised summary.
5. Approve only after explicit owner confirmation. If validation fails, correct the reported fields and confirm again. Summarize approved count and outstanding issues.

## Correcting transactions

For one row use `edit_transaction` with `transactionId`. For a group of drafts from completed imports or approved transactions, show examples and get agreement first. Use `set_transaction_classification` with `transactionIds` (1–50 distinct IDs per call). Send `meaning`, `recurrence` or both as exact strings from `read_sql`, e.g. `{"meaning":"expense","recurrence":"recurring_bill"}`. Never send null. Omit unchanged fields; `unknown` sets a value. Each batch is atomic and `changed` counts rows, not fields. Verify the stored values by ID with `read_sql` before reporting success, including drafts when relevant.

## Categories and history

After adding a category or before removing one, review relevant transactions in batches. Use your own judgment, not Jev. Show proposed groups and examples, ask the owner to agree, then use the bulk category tool per group. Verify and report changed counts. Move or clear all references, including drafts, before deleting a category.
