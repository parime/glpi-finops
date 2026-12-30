### Count the contracts and licenses next to the cloud

1. **Setup > Plugins > FinOps**, **Contracts and licenses** tab: turn on the contracts, the licenses or
   both, and give the currency of these amounts (GLPI stores none).
2. **Management > FinOps > Costs**, **Contracts and licenses** button: each contract (**Costs** tab of
   its form) and each license (value of the **Management** tab) is listed with its end date, its amounts
   and the period they are spread over. Nothing is counted yet.
3. Tick the lines to add to the totals, choose **Count it**, then **Apply**. If the invoice already
   comes from an imported source, or if the license is followed on the Microsoft 365 page, choose that
   answer instead: it stays out of the total. A license linked to a contract that has costs is covered by
   this contract and never counted in addition.
4. The table at the top shows, for each of the last 12 months, the imported costs, the contracts, the
   licenses and the total, with one table per currency.
5. Filter on **Due soon**, **Expired** or **To check** (subscription without an active contract, active
   contract without a linked license or a current cost line), then **Export (CSV)** if needed.

Good to know: a renewed contract adds nothing until a new cost line is entered. A closed month keeps the
amounts of its closing. You only see what your GLPI rights let you read. To be warned by email before an
end date, turn on the alarms of GLPI on contracts and licenses (**Administration > Entities**,
**Notifications** tab).
