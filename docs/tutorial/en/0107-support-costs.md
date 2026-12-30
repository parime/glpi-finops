### Follow the support costs and bill the time spent

1. **Setup > Plugins > FinOps**, **Support** tab: give the default hourly rate, the own rate of some
   technicians and the task categories not billed (travel, internal training...). Empty rate: the task
   is listed without amount; 0: free of charge.
2. **Management > FinOps > Costs**, **Support costs** button: choose the months and the grouping
   (entity, category, group, technician, requester or type). The table adds up the costs entered in the
   **Costs** tab of the tickets, problems and changes; the time of the tasks is shown next to them and
   never added. A dash means "nothing entered".
3. **Time spent by customer** button: choose the customer (an entity) and the month. Each ticket task
   has its line and its status: to bill, covered by a time credit, category not billed... Correct in
   GLPI the tasks without duration reported at the top of the page.
4. **Export the statement (CSV)** gives the detail to attach to the invoice; **Export for accounting**
   uses the format set for the accounting export.
5. Once the month is over, **Close the month** freezes the lines: a later change in GLPI no longer
   changes the statement and a closed task is never billed twice. **Reopen** reads GLPI again.
6. In the **Allocation** tab, tick **Add the support costs** to include them in the showback by entity
   or cost center.

You only see what your GLPI rights let you read: a partial statement is flagged and can be neither
closed nor sent to accounting.
