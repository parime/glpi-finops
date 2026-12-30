### Find the Microsoft 365 licenses paid for and not used

1. In the Microsoft Entra admin center, **App registrations**: register an application for GLPI only,
   then create a client secret for it (**Certificates & secrets**, **Value** column, shown only once).
   Note the expiry date of the secret.
2. **API permissions > Add a permission > Microsoft Graph > Application permissions**, then **Grant
   admin consent**. Both permissions only allow reading:
   - `LicenseAssignment.Read.All`, the only required one: licenses bought, assigned and suspended;
   - `User.Read.All`, **optional**: licenses still assigned to disabled accounts. It lets the
     application read the user profiles; grant it only if this figure is useful to you.
3. **Setup > Plugins > FinOps**, **Cost sources** tab, **Microsoft 365 licenses (Microsoft Graph)**
   card: **Add a Microsoft 365 tenant**. Give a name, the entity, the directory (tenant) ID, the
   application (client) ID and the secret. Tick **Also count the licenses of disabled accounts** only
   with the second permission. **Test the connection**.
4. **Management > FinOps > Optimization**, **Microsoft 365 licenses** button, then **Read the
   licenses**. A table shows, for each product, the licenses bought, assigned, available and suspended.
   A figure Microsoft did not give is shown as **Not verified**, never as zero.
5. **Give the price** of each product: enter it as on your invoice (per month or per year), or take it
   from a GLPI contract. With a contract, its cost lines in progress, which have a start date and an end
   date, are brought to one month then divided by the number of licenses bought. The contract must cover
   this product only.
6. The page shows the estimated monthly saving, one line per currency. It is obtained only if your
   organization buys fewer licenses at the next renewal.
7. **Create a ticket** creates, on this click only, a pre-filled review ticket. **Follow the decisions**
   opens the recommendations: accept them, or dismiss them with a reason (fictitious example: "licenses
   kept for the January hires").

Good to know:

- The plugin never removes a license and never changes an account.
- It only stores numbers: no name, no address, no list of accounts.
- These amounts are **not added to the cost totals**: your Microsoft invoice may already be imported,
  and the same license would be counted twice.
- A disabled account may keep its license on purpose (notice period, shared mailbox): check before
  acting.
- For a daily read, tick **Read by the scheduled task**, then enable the `m365licenses` task in **Setup >
  Automatic actions**.
- Only the worldwide Microsoft service is read (`login.microsoftonline.com` and `graph.microsoft.com`),
  not the national clouds.
