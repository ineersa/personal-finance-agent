# Spending against a budget

Continue the `WITH p AS (…), v AS (…)` from SKILL.md. The figures are sample data.

"My budgets for September 2026 are Groceries 450 and Utilities 120. How did I do?"

```sql
, budget(name, budget) AS (VALUES ('Groceries', 450.0), ('Utilities', 120.0))
SELECT b.name, b.budget, ROUND(COALESCE(SUM(s.net), 0), 2) AS net,
  ROUND(b.budget - COALESCE(SUM(s.net), 0), 2) AS remaining,
  ROUND(100 * COALESCE(SUM(s.net), 0) / b.budget, 1) AS used_percent,
  COALESCE(SUM(s.net IS NULL AND s.found), 0) AS missing, COUNT(DISTINCT c.id) AS categories
FROM budget b LEFT JOIN category c ON c.name = b.name
LEFT JOIN (SELECT category_id, 1 AS found, CASE WHEN meaning = 'refund' THEN -value ELSE value END AS net
  FROM v WHERE meaning IN ('expense', 'refund')) s ON s.category_id = c.id
GROUP BY b.name
```

| Category | Net spent | Budget | Remaining | Used |
| --- | ---: | ---: | ---: | ---: |
| Groceries | 485.84 | 450.00 | -35.84 | 108.0% |
| Utilities | 96.23 | 120.00 | 23.77 | 80.2% |

Answer: groceries were CAD 35.84 over the budget.

`categories` must be 1: 0 means no such category, more means the name is ambiguous. The budget is the owner's figure and is not saved.
