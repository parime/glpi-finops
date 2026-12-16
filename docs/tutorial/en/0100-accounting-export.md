### Export the costs of a month for accounting

1. **Setup > Plugins > FinOps**, **General** tab: choose the format your accounting software
   imports. **Accounting export: column separator** (semicolon by default), **decimal separator**
   (comma by default) and **encoding** (UTF-8 with byte order mark, which opens with its accents in
   Excel; Windows-1252 or ISO-8859-15 for older software).
2. **Management > FinOps > Allocation**, **Accounting export** box: choose the **Month** (for
   example `2026-10` with the fictitious costs of the allocation step), then **Export for
   accounting**. The file has one row per entity, cost center and currency: month, entity, entity
   ID, cost center (empty for the costs without a `cost-center` tag), amount, currency and number of
   cost lines. Only the entities you are working in are exported; a value starting with `=`, `+`,
   `-` or `@` is prefixed with an apostrophe so that no spreadsheet runs it as a formula.
3. To freeze the month once it has been sent, tick **Close the month** before exporting. The costs
   of this month can then no longer be imported or deleted in these entities: a new import counts
   them apart ("in a closed month") and an import that holds costs of the month can no longer be
   deleted.
4. The **Export journal** keeps every export (date, author, month, entity, number of rows, totals,
   format) and every reopening. The **Closed months** are listed above it; **Reopen** (purge right)
   makes the month editable again in your entities, for example to import a corrected invoice, then
   export and close it again.

The accounting export needs the update right on FinOps: it is recorded and can close the month.
With the read right only, the showback statement can still be exported in CSV.
