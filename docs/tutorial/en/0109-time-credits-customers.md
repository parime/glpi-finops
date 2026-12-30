### Rate a credit by category, hand over a statement and open the customer view

1. **Management > FinOps > Budgets**, **Time credits** button, open a credit. In **Rates by task
   category**, choose a category (empty: all those without their own rate), the hourly rate and its first
   day. For an increase, add a new rate with its date: older tasks keep the old one. The value of the
   consumed time is shown by rate; the amount is rounded to the cent for each rate, on the total of its
   hours.
2. **Management > FinOps > Costs > Support costs > Time spent by customer**: choose the customer and the
   month. **Time credits at the end of the month** gives the credit, the time used and the time left of
   each credit. **Close the month** keeps these figures with the lines.
3. **Customer statement (PDF)** produces a document per customer, without technician names or amounts;
   **PDF with rates and amounts** adds the rates and amounts. A month that is not closed is marked
   "Provisional". You need the right to see all tickets and private tasks, so that no task is missing.
4. To let customers follow their own balance: **Administration > Profiles**, open the profile of your
   customers (simplified interface), **FinOps** tab, tick **Read** on the **Customer view of the time
   credits** line. At their next login they find **Plugins > FinOps** in their menu.

The customer view shows the credits of the active entity, the name given to each credit, and the detail of
only the tickets and tasks the person can read in GLPI; the time of the other tasks is given as one total.
It never shows a rate, an amount, a comment or the reason why a task is not counted. A credit set on a
contract of the parent entity is not listed, because its balance is shared between several customers.
