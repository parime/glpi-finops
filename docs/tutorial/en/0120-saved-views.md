### Save a cost view and receive it by email

1. Open **Management > FinOps > Costs**, then **Saved views**, and click **New view**.
2. Give a name, choose the period (current month, previous month or last 12 months), the grouping and,
   if needed, a provider, an account or a service. The period moves forward by itself.
3. The view stays personal unless you choose a group. Sharing a view or sending it to others needs the
   **Link resources to assets, manage budgets** right of the plugin.
4. In **Send by email**, choose **Every week**, **Every month** or **When the previous month is closed**
   (closed in the **Allocation** tab). Then add people or groups: you are the first recipient.
5. An administrator turns the sending on once: **Setup > Automatic actions**, action
   **costviewreports**. The text of the message is set in **Setup > Notifications**, template
   "FinOps - Cost view report".

Each person only receives the costs of the entities they may read, computed when the message is sent. A
disabled account, or one without the right, receives nothing. The same period is never sent twice: the
**sending log** of the view says what was sent, and why the rest was not. The message holds the first 50
lines; the whole view and its CSV file open in GLPI.
