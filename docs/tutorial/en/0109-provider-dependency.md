### Measure how much you depend on a provider

1. **Management > FinOps > Costs**, **Provider dependency** button: each provider is listed with its share
   of the spending, its cost over the period and its cost in the last complete month. Choose 1, 3, 6 or 12
   months; the current month, incomplete, is never counted.
2. Below the tables, **Link a provider to a GLPI supplier**: choose for example `aws`, then the supplier in
   GLPI, and click **Link**. A cost provider can have several suppliers.
3. If the GRC Manager plugin is active, the criticality and the open risks of the supplier are shown next
   to its name, with the business processes that depend on it.
4. The **Cost of the business processes** table adds up the costs of the items linked to each process in
   GRC Manager (**Dependencies** tab) and to a resource in FinOps.

Good to know: an item shared by several processes counts in each of them, so do not add their costs up.
Linking a supplier requires the FinOps update right and access to the entity of the supplier. You only see
the suppliers and the processes that GLPI and GRC Manager let you read; nothing is changed in GRC Manager.
