### Know the full cost of an application

1. In GLPI, **Management > Appliances**, open an application and add its servers and software in the **Items**
   tab, its contracts in the **Contracts** tab.
2. In FinOps, link the billed resources to these servers or to the application (**Resources** tab), then choose
   the contracts and licenses to count (**Costs > Contracts and licenses**).
3. The **Cost** tab of the application gives the total of the last 12 complete months, the detail by nature and
   by month, then each item with the share that is counted. **No known cost** shows what the total is missing.
4. **Management > FinOps > Costs**, **Application costs** button: the total of each application over 1, 3, 6 or
   12 months, one table per currency.

The rule: each cost is counted only once, and what several items or applications share is divided equally
between them. Example: a server at 100 € per month used by two applications counts for 50 € in each; a contract
covering four servers, only one of them in the application, counts for a quarter.

Good to know: the total is marked **partial** if your rights or entities hide an item from you. The links of
today apply to every month shown, even closed ones. The purchase price of the equipment is not counted. If the
GRC Manager plugin is active, the business processes that depend on the application are shown too.
