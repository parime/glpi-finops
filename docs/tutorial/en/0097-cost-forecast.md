### Forecast the costs and follow their trends

1. **Management > FinOps > Costs**, **Forecast and trends** button: one section per currency. The left card projects the end of
   the current month (cost consumed, number of days known and likely range); the next ones forecast
   the next three months, each with its range.
2. At least 3 complete months of costs are needed to forecast the next months. Example (fictitious
   data): 100, 110 and 120 EUR in January, February and March give a forecast that continues the
   increase of 10 EUR a month.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-01-01,demo-cloud,demo-account,Compute,vm-demo,100,EUR
   2026-02-01,demo-cloud,demo-account,Compute,vm-demo,110,EUR
   2026-03-01,demo-cloud,demo-account,Compute,vm-demo,120,EUR
   ```

3. The table of months shows the known costs, the current month and then the forecast months. The
   **Trend by provider** and **Trend by service** tables give, for each one, the cost of the last
   month, the monthly average and a **Rising**, **Falling** or **Stable** badge.
4. Compare with **Management > FinOps > Budgets** to act before an overrun.
5. On the GLPI dashboard, the **FinOps: projected cost at the end of the month** and **FinOps: costs
   of the last months and forecast** cards show these figures in the main currency.
