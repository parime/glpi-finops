### Follow reservations and savings plans

1. In **Management > FinOps > Import**, import an **AWS Cost and Usage Report**, an **Azure** cost export or a
   **FOCUS** export. A file imported before the version that brings this page must be deleted from the import
   log, then imported again.
2. Open **Management > FinOps > Optimization**, then **Commitments**.
3. Look, in this order, at:
   - **End dates**: the commitments that end soon. **Create the contract in GLPI** prepares a contract that
     carries the end date; you need the right to create a contract. Nothing is created without this click.
   - **Utilization**: how much of what you reserved was used. A large unused amount is money lost.
   - **Coverage**: the share of your usage that goes through a commitment, service by service.

Good to know:

- **Not in the export** means that the file does not give the information, not that the value is zero. For
  Azure, utilization needs the **amortized** cost export.
- Only the AWS export gives the end date. For Azure and FOCUS, check it with the provider.
- Coverage counts all the usage of a service, even what no commitment can cover: it can be lower than in the
  console of the provider.
