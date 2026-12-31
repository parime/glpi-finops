### Read the carbon footprint next to the costs

Off by default. FinOps shows emissions in kg CO2e: the **provider figures**, imported from a file, and, if you want, an
**estimate** for the rest. The two are never added together.

1. **Setup > Plugins > FinOps**, **General** tab, **Carbon footprint** card: tick **Show the carbon footprint**. To
   estimate the costs without a provider figure, choose a **factor set**. Save.
2. Produce the file of the provider:
   - **AWS**: Billing and Cost Management console > **Data Exports**, standard export of the **Carbon emissions** table,
     all columns, CSV format
     ([documentation](https://docs.aws.amazon.com/cur/latest/userguide/carbon-emissions-columns.html)).
   - **Azure**: **ItemDetailsReport**, **Resource** category, scopes 1, 2 and 3, for a single month, with the API or the
     script of Microsoft
     ([documentation](https://learn.microsoft.com/en-us/azure/carbon-optimization/tutorial-export-python)). The CSV file
     of the portal is not read.
   - **Google Cloud**: **Carbon Footprint** export to BigQuery, then the table in JSON (one object per line) or the
     result of the query published by Google
     ([documentation](https://docs.cloud.google.com/carbon-footprint/docs/export)).
3. **Management > FinOps > Import**, **Import a carbon file** button: choose the entity that holds the costs, upload the
   file, check the preview, confirm. For Azure, also give the month and confirm the scopes: the report does not say
   them.
4. **Management > FinOps > Costs**, **Carbon** button: choose the detail (month, provider, service, region, application)
   and the period. Read the share of **costs without carbon data** first.

**How to read the figures**

| Column | Where it comes from |
|---|---|
| Provider figure | calculated by AWS, Azure or Google Cloud, scopes 1, 2 and 3 of the provider (your scope 3) |
| Estimated figure | amount spent x factor: an order of magnitude, not a measure |
| Cost without carbon data | neither of them; the reason is given below the table |

- **Market-based** takes into account the electricity contracts of the provider, **location-based** uses the average
  electricity of the place. These are two views of the same emissions: do not add them.
- An account present in the provider file is never estimated.
- By application, the figure of the resource itself is used (Azure). AWS and Google Cloud give none: the total of the
  account is shared by cost and becomes an estimate.
- On-premises machines are not estimated with the supplied set. For computers, monitors and network equipment, see the
  Carbon plugin of GLPI.

**Factor sets.** The supplied set is a United States average for hosting (EPA, version 1.3.0, public domain): 0.093 kg
CO2e per 2022 dollar. It knows neither the region nor the service. A cost in euros needs the dollar rate of that month
(step {{step:0025-currency-conversion}}). Example: €300 at 1 USD = €0.90 is 333.33 USD, that is 31 kg CO2e. For a factor
closer to your case, add your own set in the same card, with its source and its license.

**Good to know**: providers publish their figures several weeks late and correct them. Importing the file again corrects
the open months; a closed month must be reopened.
