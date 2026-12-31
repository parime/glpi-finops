### Follow a budget and be warned before it is exceeded

1. **Setup > Plugins > FinOps**, **General** tab: the **Default warning threshold** (80 %) and
   **Default exceeded threshold** (100 %) fields are proposed for every new budget; the **Cost center
   tag** (`cost-center`) is used by the budgets with a cost center scope.
2. Import a cost file (fictitious data) dated in the current month, for example ten days at 10 EUR:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-11-01,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   2026-11-02,ovhcloud,projet-demo,Public Cloud,vm-web-01,10,EUR,cost-center=MKT;env=prod
   ```

3. **Management > FinOps > Budgets**, **New budget**: name, amount and currency, **Period** (monthly,
   quarterly, yearly) and **Scope** (whole entity, one provider, one account, one cost center or a
   `key=value` tag). The **Scope value** (`ovhcloud`, `projet-demo`, `MKT` or `env=prod`) is picked
   among those of the imported costs; another one can be typed. The **More settings** block holds the
   entity, the thresholds, the **Budget owner**, who receives the alerts, and an optional **GLPI
   budget**, which links this follow-up to the
   envelope of Management > Budgets, which gets a FinOps tab.
4. For the current period, the list shows the **consumed** amount, the **projection** at the end of
   the period (the observed daily rate extended to the whole period) and the **status**: within
   budget, at risk (projection above the budget), warning threshold reached, exceeded. The **Exceeded
   budgets** and **Budgets at risk** cards filter the list; the Costs page repeats them.
5. Alerts go through the GLPI notifications: **Setup > Notifications**, template "FinOps - Budget
   alert" and three notifications (threshold reached, exceeded, projection above), targets
   **Administrator** and **Budget owner**. The **budgetalerts** automatic action (Setup > Automatic
   actions) checks every day; **Check now** does the same at once. An alert is sent once per budget,
   per period and per level; the **Alert history** of the budget keeps them.
6. To handle an overspend, open the budget: the **Create a ticket** button (budget exceeded, at its
   warning threshold or at risk) or the one on a line of the **Alert history** creates a prefilled
   ticket (period, amount, consumed, projection, link to the budget) and opens it so that you can
   complete it. Nothing is created without this click. The **Tickets of this budget** section lists
   them and the ticket gets a **FinOps** tab that leads back to the budget. A ticket still open for
   the same period is reused instead of creating a second one.
