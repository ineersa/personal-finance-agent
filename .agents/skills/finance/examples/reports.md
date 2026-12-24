# PDF reports

Make one only when the owner asks for a PDF, report or document to keep. Only the chat can do this.

1. Take the figures from this conversation, or query them first with the checks from SKILL.md. Approved records only, unless the owner asks for drafts. Without records, say so instead of making a report.
2. Write a script with `report.py`, which has the whole layout, and save the PDF in `/hatfield/project/reports` under a new name. Values that come from a query go in as they are: export many rows with `export_sql` and read the file.
3. Add up the rows in the script and compare them with the total from SQL (`assert`).
4. Call `share_report` with the path and a title that names the subject and the period. The chat then shows the download button: do not add a link.
5. Answer in one or two sentences: what is in it, the main figure, and what is missing, with only figures copied from the report or a query.

```python
import sys
sys.path.insert(0, "/hatfield/home/.hatfield/skills/finance/examples")
from report import bars, figures, heading, lines, note, table, text, write

rows = [("Groceries", 5, 485.84), ("Education", 1, 109.05)]  # name, count, float amount
total = 594.89
assert abs(sum(r[2] for r in rows) - total) < 0.005
write(
    "/hatfield/project/reports/spending-2026-09.pdf",
    "Spending in September 2026",
    "1 to 30 September 2026 · CAD · all accounts, approved transactions",
    figures([("Spent", "CAD 594.89"), ("Refunds", "CAD 0.00"), ("Net", "CAD 594.89")]),
    heading("By category"),
    bars([r[0] for r in rows], [r[2] for r in rows], "CAD"),
    table(["Category", "Payments", "CAD"], rows, total="Total"),
    note("USD purchases are converted at the rate of their own day, so those amounts are approximate."),
)
```

- `total="Total"` adds up every number column. Leave it out for a table that shows only a part, such as the largest payments.
- Order: key figures, the chart, the table behind it, then details such as the largest payments. One chart per question; `lines(months, {"Spent": [...]}, "CAD")` for a trend, with at most six lines.
- Give `bars` all categories: it adds the smallest together when there are more than ten (`other="Other"` is their name). The table lists all.
- The line under the title says the period, the currency and what is covered. The note says what is missing or converted. If nothing is, leave it out.
- Only facts from the records. A conclusion or advice belongs in it only when the owner has already seen it in this chat, or asks for it.
- Use the owner's language, also for the headings.
