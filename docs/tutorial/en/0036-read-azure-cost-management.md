### Read the Azure costs through the Cost Management API

1. In the Microsoft Entra admin center, **App registrations**: register an application for GLPI
   only, then create a client secret for it (**Certificates & secrets**, **Value** column, shown
   only once). Note the expiry date of the secret.
2. In the Azure portal, on the subscription: **Access control (IAM) > Add role assignment**, role
   **Cost Management Reader**, assigned to this application. This role only allows reading costs:
   the plugin never changes anything in Azure. The Cost Details API covers Enterprise Agreement and
   Microsoft Customer Agreement subscriptions; for the others, import the export file.
3. **Setup > Plugins > FinOps**, **Cost sources** tab, **Azure subscriptions (Cost Management API)**
   card: **Add an Azure subscription**, give a name, the entity, the subscription ID, the directory
   (tenant) ID, the application (client) ID, the secret, the cost read (actual or amortized, the
   same as for the export files), the number of months and the number of calls allowed per read.
   The secret is encrypted by GLPI and never shown again; an empty field keeps it. **Test the
   connection** checks the service principal and its role.
4. **Management > FinOps > Import**, **Read from Azure Cost Management** card: click **Read now**.
   Azure prepares one report per finished month (often in about a minute); if it is not ready yet,
   the message says when to click again, and the report is then fetched without being asked for
   again. The lines arrive with the same columns as the Azure export file.
5. A month is read once it has been over for 5 days, then never asked for again. A month already
   imported from an export file of the same subscription is left out, so as not to count the same
   costs twice.
6. Optional: tick **Read by the scheduled task**, then enable the `azurecostdetails` task in
   **Setup > Automatic actions** (disabled when installed). It calls Azure only for a finished month
   not read yet, or to follow a report being prepared.
