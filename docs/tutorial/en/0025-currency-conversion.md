### See one total when costs are in several currencies

1. **Setup > Plugins > FinOps**, **Reference currency** field: enter a code, for example `EUR`. When empty, nothing
   is converted.
2. **Management > FinOps > Import**, **Monthly exchange rates** block: enter the rate of each month, or import a CSV
   file. You must be allowed to import costs in the root entity, because the rates serve every entity.
3. **Management > FinOps > Costs** then shows the **Converted total** next to the original amounts, with the rates
   used. So do **Contracts and licenses**, **Application costs** and the **Cost** tab of an application.

**Direction of the rate**: it is the value of 1 unit of the other currency, in your reference currency. If 1 USD is
worth 0.92 EUR and your reference is the euro, enter `0.92`.

Example of a CSV file:

```csv
month,currency,rate,reference_currency
2026-01,USD,0.92,EUR
2026-01,GBP,1.15,EUR
```

The `reference_currency` column is optional: it prevents importing a file made the other way round. If one line is
wrong, nothing is imported.

Good to know:

- A rate is missing? The amount of that month is not converted, it is flagged and the total is marked **partial**.
- Once a month is closed, its rates no longer change. Reopen the month to correct them; a missing rate can be
  added.
- The accounting export, dashboards, budgets and saved views stay in the original currency.
