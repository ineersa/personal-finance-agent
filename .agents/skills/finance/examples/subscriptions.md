# Subscriptions and foreign currency

Continue the `WITH p AS (…), v AS (…)` from SKILL.md. The figures are sample data.

"What did I spend on subscriptions in September 2026?" Use `recurrence`, not a category with a similar name. Recurring bills are not subscriptions.

```sql
SELECT description, amount, currency, meaning, ROUND(value, 2) AS cad,
  ROUND(SUM(CASE WHEN meaning = 'refund' THEN -value ELSE value END) OVER (), 2) AS net_total,
  SUM(value IS NULL) OVER () AS missing
FROM v WHERE recurrence = 'subscription' AND meaning IN ('expense', 'refund')
ORDER BY value DESC
```

Answer: MELODY CLOUD, CAD 12.99, and CIRRUS NOTES, USD 8.50 (about CAD 11.73): about CAD 24.72 together.

These are recorded charges, not contracts. Do not state a renewal date, and multiply by twelve only as a scenario that the owner asked for.

Keep original amounts per currency (`GROUP BY currency`) beside the converted total. Reference rates are not the bank's own rate, and `is_provisional = 1` makes a value provisional.
