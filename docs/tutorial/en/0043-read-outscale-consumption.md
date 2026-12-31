### Read the OUTSCALE consumption

1. At OUTSCALE, create an **EIM user** whose policy only allows the `api:ReadConsumptionAccount` action, then
   an **access key** for this user
   ([OUTSCALE guide](https://docs.outscale.com/en/userguide/Tutorial-Getting-Your-Consumption-Using-an-EIM-User.html)).
   Note the access key ID, the secret key and the region of the account.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **OUTSCALE accounts** card: add an account with a
   name, the entity, the region, the two keys and the number of months read. For a paying account, **Also
   read the linked accounts** adds their consumption. **Test the connection** checks the key without
   importing anything. The keys are encrypted by GLPI and never shown again; empty fields keep them. Changing
   the region requires entering them again.
3. **Management > FinOps > Import**, **Read from OUTSCALE** card: click **Read now**. The OUTSCALE account
   number arrives as the account, the service (`TinaOS-FCU`, `TinaOS-OSU`...) as the service, and the virtual
   machine or volume as the resource.
4. **Management > FinOps > Resources**: link each resource to its asset or application.
5. Good to know: the read stops at yesterday and gives one total per month and resource, without a detail
   per day; these totals are left out of the anomaly detection. The current month is corrected at each read;
   a closed month never changes. If OUTSCALE has not computed the last days yet, the read stops at the last
   available day and says so.
6. Prices: only the prices and the currency given by OUTSCALE are used. A line without a price is counted
   and left out, never estimated; without a currency, nothing is imported. OUTSCALE gives these amounts for
   information: only the invoice is binding. For a missing amount, import the invoice figures with the
   **generic CSV** format.
7. This source follows the official OUTSCALE documentation; it has **not been tried with a real account
   yet**. Compare the first month read with the invoice, and report any difference on GitHub.
