# Spending

Continue the `WITH p AS (…), v AS (…)` from SKILL.md. The figures are sample data.

## Totals by month

"Why did I spend more in September than in August 2026?" Set `p` to 2026-08-01 and 2026-10-01.

```sql
SELECT month,
  ROUND(SUM(CASE WHEN meaning = 'expense' THEN value ELSE 0 END), 2) AS gross,
  ROUND(SUM(CASE WHEN meaning = 'refund' THEN value ELSE 0 END), 2) AS refunds,
  ROUND(SUM(CASE meaning WHEN 'expense' THEN value WHEN 'refund' THEN -value ELSE 0 END), 2) AS net,
  SUM(meaning IN ('expense', 'refund') AND value IS NULL) AS missing,
  SUM(meaning = 'unknown') AS unknown
FROM v GROUP BY month ORDER BY month
```

| Month | Gross | Refunds | Net |
| --- | ---: | ---: | ---: |
| August | 2,876.86 | 144.93 | 2,731.93 |
| September | 2,905.29 | 0.00 | 2,905.29 |

Answer: purchases rose by only CAD 28.43. Net spending rose by CAD 173.36, mostly because August had CAD 144.93 of refunds. Let SQL calculate the differences too. To explain a change further, compare the categories of both months; do not guess from descriptions.

A month without records has no row: that is no data, not zero.

When `missing` is not 0, list those transactions in their own currency (`WHERE value IS NULL`), and call the rest a partial figure.

## By category

```sql
SELECT COALESCE(c.name, 'Uncategorized') AS category,
  ROUND(SUM(CASE WHEN meaning = 'refund' THEN -value ELSE value END), 2) AS net,
  ROUND(100 * SUM(CASE WHEN meaning = 'refund' THEN -value ELSE value END)
    / SUM(SUM(CASE WHEN meaning = 'refund' THEN -value ELSE value END)) OVER (), 1) AS share,
  ROUND(SUM(SUM(CASE WHEN meaning = 'refund' THEN -value ELSE value END)) OVER (), 2) AS total,
  SUM(value IS NULL) AS missing
FROM v LEFT JOIN category c ON c.id = v.category_id
WHERE meaning IN ('expense', 'refund')
GROUP BY v.category_id ORDER BY net DESC
```

This is net spending: say so. For gross spending use only `meaning = 'expense'`. Give no shares when `missing` is not 0.
