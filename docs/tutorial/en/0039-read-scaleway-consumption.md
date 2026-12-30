### Read the Scaleway consumption

1. In the Scaleway console, create an **IAM application** with a policy that only contains the
   `BillingReadOnly` permission set, at Organization level, then an **API key** for this application.
   Note the secret key and the Organization ID.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **Scaleway accounts** card: add an account with a
   name, the entity, the Organization ID, the secret key and the number of months read. **Test the
   connection** checks the key without importing anything. The key is encrypted by GLPI and never shown
   again; an empty field keeps it. Changing the organization requires entering it again.
3. **Management > FinOps > Import**, **Read from Scaleway** card: click **Read now**. The project arrives
   as the account and the resource, the product category as the service.
4. **Management > FinOps > Resources**: link each project to a GLPI application. In **Allocation**, a rule
   on the account (project) gives the cost centre.
5. Good to know: Scaleway gives one total per month, without a detail per day. The current month is
   corrected at each read; a closed month never changes. Discounts (given as a single total) and taxes are
   not imported: the invoice may differ. These totals are left out of the anomaly detection.
