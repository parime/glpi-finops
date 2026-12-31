### Spot sudden cost increases (anomalies)

1. **Setup > Plugins > FinOps**, **General** tab: **Anomaly threshold** (3 times the usual spread),
   **Anomaly reference window** (28 days), **Minimum increase of an anomaly** (10, in the currency of
   the costs) and the **Send a GLPI notification for each new anomaly** switch (off by default;
   recipients in Setup > Notifications, notification "FinOps - Cost anomaly").
2. Import daily costs over at least a week. Example (fictitious data): a service at 20 EUR a day that
   jumps to 200 EUR on the last day.

   ```csv
   date,provider,account,service,resource,cost,currency
   2026-11-01,demo-cloud,demo-account,Compute,vm-demo,20,EUR
   2026-11-02,demo-cloud,demo-account,Compute,vm-demo,20,EUR
   ...
   2026-11-15,demo-cloud,demo-account,Compute,vm-demo,200,EUR
   ```

3. **Management > FinOps > Anomalies**: the **How anomalies are detected** block, to open below the list,
   recalls the method
   with the current thresholds. **Detect now** checks again the last 31 days of the session
   entities; the `costanomalies` automatic action does it every day for all entities.
4. Each row gives the day, the provider and service, the **cost of the day**, the **usual daily
   cost** (median of the previous days), the increase and its severity (**Moderate** or **Strong**,
   with the score). Each currency is its own series: amounts are never added across currencies.
5. On the GLPI dashboard, the **FinOps: cost anomalies of the last 30 days** card gives their number
   and opens this page.
