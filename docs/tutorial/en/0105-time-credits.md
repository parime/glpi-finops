### Follow a time credit on a contract

1. **Management > Contracts**, open the contract of the customer (for example "Support Demo SA
   2027"), tab **Time credits**, **Add a credit period**: first and last day, unit (hours or days,
   with the number of hours in a day), quantity bought (`0.5` for half a day), rounding of each task,
   carry over of the previous period, warning thresholds (80 % and 100 % by default), time credit
   manager and optional hourly rate.
2. Link the tickets of the customer to the contract (**Contracts** tab of the ticket). Technicians
   enter their tasks with their duration as usual: nothing else to do.
3. The ticket gets a **Time credits** tab: balance of the credit, time counted on this ticket, list of
   the tasks. A credit nearly or fully used up is flagged there. **Do not count** removes a task from
   the count (warranty, goodwill) with a reason; the task stays in GLPI.
4. **Management > FinOps > Budgets**, button **Time credits**: every credit, filters **To watch** and
   **Overrun**. The page of a credit gives the **statement** of the period or of one month and the
   **CSV export** to send to the customer.
5. Alerts go through the GLPI notifications (template "FinOps - Time credit alert", targets
   **Administrator** and **Time credit manager**) for the credits whose **Send the GLPI
   notification** box is ticked. The automatic action **timecreditalerts** checks every day; **Check
   now** does the same at once.
