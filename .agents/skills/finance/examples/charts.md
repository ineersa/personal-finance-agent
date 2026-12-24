# Charts

Draw a chart for a breakdown, ranking, trend or comparison, or when asked. Skip it for one or two figures. Usually one is enough. Calculate the values in SQL first, and send only the rounded numbers that the chart shows, as JSON numbers.

- Categories: horizontal bars, smallest first, so that the largest is at the top. More than about eight: add the rest together in SQL as "Other".
- A few months, or actual against budget: grouped bars, one record per month or category, with one field per series.
- A long period: a line with `xIsTime` and dates such as 2026-09-01. Keep a month without records as null, not 0.
- Donut: only for a few positive parts of a complete total.

```json
{
  "type": "bar", "horizontal": true,
  "title": "Net spending by category, September 2026",
  "data": [{"category": "Groceries", "Net (CAD)": 485.84}, {"category": "Housing", "Net (CAD)": 1480}],
  "x": "category", "y": ["Net (CAD)"], "xAxisLabel": "CAD"
}
```

The title names the measure and the period. The page shows the chart itself: do not add a link or an image. Give the exact figures in a table. If the chart fails, the table is still a complete answer.
