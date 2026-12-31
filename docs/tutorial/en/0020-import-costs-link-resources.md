### Import costs and link a resource to a computer

1. Prepare a CSV file (fictitious data) whose first line gives the column names:

   ```csv
   date,provider,account,service,resource,cost,currency,tags
   2026-10-01,aws,123456789012,Amazon EC2,i-0demo01,12.40,USD,team=web;env=prod
   2026-10-01,ovhcloud,projet-demo,Public Cloud,b2-7-demo,3.10,EUR,
   ```

   The `date`, `provider` and `cost` columns are required; other names are accepted
   (`subscription`, `amount`, `resource_id`...), French names included, with or without accents
   (`jour`, `fournisseur`, `compte`, `montant`, `devise`...). An English name wins over a French
   one. If the file has both `Coût` and `Montant` and no English name, it is refused and the message
   names the columns: keep only one. Separator: comma, semicolon or tab.

   An export in the **FOCUS** format (FinOps Open Cost and Usage Specification 1.0 or later,
   https://focus.finops.org/focus-specification/), produced by AWS, Azure, Google Cloud or Oracle,
   is uploaded as is: it is recognised from its columns and the preview shows the **FOCUS format**
   badge. The imported cost is the billed cost (`BilledCost`), all charge categories included
   (usage, purchases, taxes, credits, adjustments); the date is `ChargePeriodStart`, the account
   `SubAccountId` (or `BillingAccountId`), the resource `ResourceId`.

   An **AWS Cost and Usage Report** (legacy CUR or CUR 2.0 from AWS Data Exports,
   https://docs.aws.amazon.com/cur/latest/userguide/data-dictionary.html) is uploaded as is, as a
   `.csv` or compressed as `.csv.gz`: the preview shows the **AWS CUR format** badge. The imported
   cost is the unblended cost (`UnblendedCost`), all line item types included; the provider is
   `aws`, the account `UsageAccountId`, the resource `ResourceId`. The `resourceTags/user:*` tags
   of the legacy CUR are kept without the `user:` prefix (CUR 2.0 stores tags in a column whose CSV
   form AWS does not document: they are not read).

   An **Azure Cost Management** "Cost and usage details" export (actual or amortized cost,
   https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields)
   is uploaded as is, as a `.csv` or `.csv.gz`: the preview shows the **Azure export** badge, with
   "actual cost" or "amortized cost" when the file tells. The imported cost is
   `CostInBillingCurrency` (before credits and taxes); the provider is `azure` (or the `Provider`
   column), the account `SubscriptionId`, the resource `ResourceId`, the tags `Tags` (JSON object).
   For a period, import the actual **or** the amortized export, not both: commitments
   (reservations, savings plans) would be counted twice.

   The **Google Cloud billing export** to BigQuery cannot be downloaded directly as CSV, because it holds
   nested data. The import page gives the query to run in the BigQuery console (**Google Cloud: run one
   of these queries**): put the name of your table in it, run it, then **Save results** as CSV and upload
   that file. The preview shows the **Google Cloud, standard export** (or **detailed**) badge. A new file
   for the same month corrects the revised amounts without creating duplicates; the preview announces
   these corrections and the button becomes **Import and correct**. See also "Read the Google Cloud costs in BigQuery".
2. **Management > FinOps > Import**: choose the entity, upload the file, click **Preview**. The
   preview counts the new, already imported and rejected lines (with the line number and the
   reason); nothing is written yet.
3. Click **Import the new lines**. Importing the same file again creates no duplicate; the log at
   the bottom of the page keeps every import, which can be deleted with its lines.
4. **Management > FinOps > Costs**: the cost of the month in progress, then one table per currency,
   months as rows, providers as columns.
   The orange card counts the resources not yet linked to an asset.
5. **Management > FinOps > Resources**: click a resource marked "Not linked", choose the asset type
   (computer, appliance, network device) and the asset, then **Link**. The computer gets a
   **FinOps** tab with its resources and their cost by month.
