### Read the savings recommendations of Azure Advisor and AWS Cost Optimization Hub

1. Prerequisite: an AWS account (chapter "Read the AWS costs through Cost Explorer") or an Azure
   subscription (chapter "Read the Azure costs through the Cost Management API") already set. On
   AWS, enable **Cost Optimization Hub** in the AWS Billing and Cost Management console (no extra
   charge) and add the `cost-optimization-hub:ListRecommendations` action to the IAM policy of the
   key. On Azure, the **Cost Management Reader** role already given is enough.
2. **Setup > Plugins > FinOps**, tab **Cost sources**: edit the account or the subscription, tick
   **Also read the savings recommendations**, then **Save**.
3. **Management > FinOps > Optimization**, button **Provider recommendations**. The block **Where
   the recommendations come from** lists the ticked accounts; **Read the recommendations** queries
   the provider, read only, and shows the result (new, updated, no longer proposed). For a daily
   read, enable the `providerrecommendations` task in **Setup > Automatic actions**.
4. The cards give the **Identified** and **Achieved monthly savings**, one line per currency, and
   the number of recommendations to review. Each line shows the resource (link to its FinOps record
   and to the linked GLPI asset when they are known), the recommendation (current state, then
   target), the estimated monthly saving and the status at the provider.
5. **Change the status**: **Accepted** when the team will make the change, **Dismissed** with a
   required reason (fictitious example: "one-year commitment refused"). An accepted recommendation
   that the provider no longer proposes after a read becomes **Achieved** and counts in the achieved
   savings; a recommendation not accepted that disappears becomes **No longer proposed**.
6. **Create a ticket** creates, on this click only, a prefilled ticket (resource, recommendation,
   saving) and opens it to be completed; the line then offers **Open the ticket**.
7. GLPI dashboard: add the card **FinOps: identified and achieved savings (provider
   recommendations)**. The plugin never applies, postpones or dismisses anything at the provider.
