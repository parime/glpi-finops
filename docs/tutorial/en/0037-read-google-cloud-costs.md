### Read the Google Cloud costs in BigQuery

1. In the Google Cloud console, **Billing > Billing export**: turn on the **standard** export (costs per
   project and service) or the **detailed** one (cost of each resource) to a BigQuery dataset
   (https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-setup). The first data can take
   several hours to arrive; earlier months are not all filled in.
2. Create a **service account** for GLPI only, with just two roles: **BigQuery Data Viewer** on this
   dataset, and **BigQuery Job User** on the project that runs the queries. Create a **JSON** key for it.
3. **Setup > Plugins > FinOps**, **Cost sources** tab, **Google Cloud connections (BigQuery)** card: **Add
   a Google Cloud connection**, give a name, the entity, the full name of the table
   (`project.dataset.gcp_billing_export_v1_...`), the number of months and the volume limit, then paste
   the whole content of the JSON file. The key is encrypted by GLPI and never shown again; an empty field
   keeps it. **Test the connection** checks the key and the rights, and imports nothing. Then delete the
   JSON file from your computer.
4. **Management > FinOps > Import**, **Read from Google Cloud** card: click **Estimate**. Google bills a
   query by the volume it reads (https://cloud.google.com/bigquery/pricing); the estimate is free and
   shows that volume. Then click **Read now**. A read that would exceed the limit (10 GiB at first) is
   refused before it runs, and is not billed.
5. The costs arrive by day, project and service. Credits and discounts are separate negative lines; taxes,
   adjustments and rounding errors are imported too, so that the total matches the invoice. The Google
   labels are kept, with `gcp:credit_type`, `gcp:cost_type` or `gcp:adjustment_type` on these lines.
6. Good to know: the month of a line is the month of its **invoice**, which can differ from the day of use
   (usage at the end of August may be invoiced in September). The monthly tables and the accounting export
   follow the invoice; budgets, anomalies and forecasts follow the day of use, in Pacific time as at
   Google.
7. Google can add late lines afterwards: reading again corrects the amounts already imported, without
   duplicates. A closed month never changes. A month already imported from another source for the same
   project (FOCUS file, other type of export) is left out, so as not to count the same costs twice.
