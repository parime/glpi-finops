### Estimate the cost of a request before deploying it

The data in this example is made up. The estimate is made on a ticket, a change or a project. It stays an
estimate: it is never added to the costs, to the committed amounts or to the budgets.

1. **Setup > Plugins > FinOps**, **Purchases** tab: turn on **Use estimates** and save. **Allow the
   Azure public prices** is a separate, optional choice.
2. Open the ticket "New payroll server", **FinOps estimate** tab.
3. Under **Add a resource**: "Payroll licence", unit price 120.50, price per **Month**, then **Add to the
   estimate**. For a price per hour, also give the hours per month: 730 for a machine that is always on, about 200
   for office hours.
4. Azure server: under **Look up an Azure public price**, enter the region `westeurope` and the size
   `Standard_D2s_v5`, then **Look up the price**. Only the region, the size and the currency go to Microsoft.
   Choose the right line (with or without Windows), then **Add to the estimate**. If Azure does not publish this
   price, the screen says so and nothing is added.
5. Server on your premises: under **On-premises virtual machine**, choose the platform and enter the vCPU, memory
   and disk. The price comes from the price list of this platform (Management > FinOps, virtualization).
6. Terraform project: produce a file with Infracost on your computer or in your integration pipeline, with one of
   the two commands shown on screen, then import it under **Import an Infracost file**. A new file replaces the
   lines of the previous one and keeps the others.
7. **Budget concerned**: choose a budget, then **Compare with this budget**. The screen shows what would be left.
   A monthly FinOps budget is compared with one month of the estimate, a yearly budget with 12 months.
8. A **This estimate is too low** banner points out the unknown or incomplete prices: complete them with the
   pencil of the line.
9. **Export the estimate (CSV)** to attach it to an approval.

For a project, open **Tools > Projects**, the project "New site", **FinOps estimate** tab: steps 3 to 9 are the same.
The **Project with its tickets and changes** box appears as soon as a ticket or a change linked to the project, or a
ticket linked to one of its tasks, has an estimate:

- each one counts once, even when it is linked to both the project and a task;
- do not enter the same resource in the project and in one of its tickets: it would count twice;
- **Partial total**: your profile cannot read some of the linked tickets or changes, their amounts are missing;
- the budget concerned and the CSV export cover the lines of the project only; sub-projects are not included.

A project template has no estimate. A project in the trash keeps its own, read only.

After the deployment, link the new server to the ticket, the change or the project in its **Items** tab. As soon as
FinOps has imported a full month of costs for it, the tab compares the estimate with the actual cost.

The public prices ignore your discounts, reservations and licences already paid for. For AWS and Google Cloud,
enter the price by hand or import an Infracost file.
