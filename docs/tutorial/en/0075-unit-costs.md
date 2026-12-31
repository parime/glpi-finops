### Follow the cost of a user, a computer or a ticket

1. Open **Management > FinOps > Costs**, then **Unit costs**, and click **New metric**.
2. Give a name ("Cloud per user"), the unit and the costs to divide (whole entity, provider,
   account, cost center or tag); the known values are offered. The currency, the entity and the alerts
   are under **More settings**.
3. Choose where the monthly values come from:
   - **typed in or CSV file** (`month;value`, for example `2026-01;250`) for customers or transactions;
   - **GLPI**: active users, computers, tickets solved in the month or results of a saved search.
     Users, computers and searches are counted as they are today: the history builds up month after
     month. Tickets can be counted again for the last 12 months.
4. Read the table: cost, value, unit cost and change. A month without a value, at zero or without
   imported cost shows **Not computable** and the reason.
5. Optional: under **More settings**, give a maximum unit cost or an increase in % to be alerted (automatic action
   `unitcostalerts`, template in Setup > Notifications).

The figures are only shown to people who see all the entities of the metric.
