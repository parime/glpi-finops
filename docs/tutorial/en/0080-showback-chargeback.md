### Allocate the costs and prepare the chargeback statements

1. **Setup > Plugins > FinOps**, **General** tab: the **Default allocation key** (pro rata of the
   direct costs) is proposed for every new chargeback rule; the **Cost center tag** (`cost-center`)
   names the cost center of a line.
2. Import a cost file (fictitious data) with tags:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-03,ovhcloud,demo-project,Public Cloud,vm-shop-01,300,EUR,cost-center=CC-SALES;app=shop
   2026-10-04,ovhcloud,demo-project,Object Storage,blog-storage,100,EUR,cost-center=CC-COM;app=blog
   2026-10-05,ovhcloud,demo-project,Network,shared-network,40,EUR,
   2026-10-06,support-demo,contract-1,Support,support,60,EUR,cost-center=CC-SHARED
   ```

3. **Management > FinOps > Allocation**: choose the months (**From**, **To**) and **Allocated by**
   (GLPI entity, cost center, tag with its **Tag key** such as `app`, service, provider or account),
   then **Show**. The **showback** statement gives the cost and share of each recipient; the
   **Unallocated** line shows the costs that do not carry the value (here the 40 EUR of untagged
   network). **Export CSV** downloads the statement.
4. **New chargeback rule**: name, entity (and child entities), **Recipients** (for example Cost
   center), **Shared costs** (the unallocated costs are always shared; you can add a cost center such
   as `CC-SHARED` or a tag `shared=yes`) and **Allocation key**: direct, pro rata of the direct costs,
   equal parts or manual key (one `CC-SALES=60` line per recipient, 100 % at most).
5. Open the rule in the list: the **Chargeback statement** of the period gives, for each recipient,
   the direct costs, the share of the shared costs and the total. With the example and pro rata, the
   100 EUR shared (40 of network and 60 of support) go 75 EUR to CC-SALES and 25 EUR to CC-COM.
   Whatever is not spread stays shown as **Unallocated**. The statement is exported in CSV to be
   sent: nothing is booked in GLPI.
