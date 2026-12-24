# Calculations with Python

Use this when SQL gets awkward: medians, spread, trends, forecasts, scenarios, reconciliation. Only the chat has the export tool and Python.

1. Export with `export_sql`. Filter and convert in SQL, with the CTEs from SKILL.md, and export only the columns you need. An empty field is a NULL: check for it.
2. Write a script in the scratch directory, then run it on the exported path. For a few lines, `python3 - <<'PY'` is enough.
3. Print the row count and a total, and compare them with SQL, so that a wrong filter shows.

"Forecast my groceries for October 2026." Export one row per month:

```sql
SELECT month, SUM(value) AS total, SUM(value IS NULL) AS missing
FROM v JOIN category c ON c.id = v.category_id
WHERE c.name = 'Groceries' AND meaning = 'expense' GROUP BY month ORDER BY month
```

```python
import sys, numpy as np, pandas as pd
d = pd.read_csv(sys.argv[1])
assert d.missing.sum() == 0 and len(d) > 2
x = np.arange(len(d)); slope, start = np.polyfit(x, d.total, 1)
spread = np.std(d.total - (start + slope * x), ddof=2)
print(len(d), d.total.sum(), "slope", slope, "next", start + slope * len(d), "+/-", 2 * spread)
```

`np.arange` assumes that no month is absent: check the months first. Say which method and months you used, and give the uncertainty: a trend that is smaller than the usual monthly variation is not a trend. Leave out a month that is not complete.
