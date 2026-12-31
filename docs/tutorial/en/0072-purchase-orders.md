### Follow the purchase orders and what is really left on a budget

The data of this example is fictitious. You need a supplier (Management > Suppliers) and a budget in
Management > Budgets with an amount and dates, for example "IT" with 10,000 EUR for the year.

1. **Setup > Plugins > FinOps**, **Purchases** tab: turn on **Use purchase orders**, choose the
   **Amounts compared with the budgets** (excluding or including tax, as in your budgets) and save.
2. **Management > FinOps > Budgets**, **Purchase orders** button, then **New order**: what is ordered, the
   number of the purchase order, the supplier and the **Budget charged**. **Create the draft**.
3. Under **Order lines**, add "14-inch laptop", asset type **Computer**, quantity 5, unit price 1000,
   tax 20, then **Add the line**. The **Budget** box tells what will be left once the order is approved.
   Attach the quote in the **Documents** tab.
4. Optional: **Create the purchase request (ticket)** opens a GLPI ticket. Choose the approver in the
   Approvals tab of this ticket; the order can be approved once the request is granted.
5. **Approve the order**: 5,000 EUR become a **Committed amount** and the **Available** amount of the budget
   drops accordingly. Nothing is sent to the supplier; **Mark as sent to the supplier** records the sending.
6. On delivery, **Receipts** tab: **In this delivery** already offers the quantity left to receive;
   set it to 2, enter the delivery note number, then **Record the receipt**. GLPI then offers to create
   the 2 computers: check the name, paste the serial numbers, **Create the records**. The supplier, price and order number are copied to their Management tab.
7. When the invoice arrives, **Invoices** tab: number, date and amounts. The screen compares what is
   ordered, received and invoiced. The invoiced amount leaves the committed amount and joins the **Spent**
   amount: it is never counted twice.
8. When nothing more is expected, **Settle the order**: what is not invoiced is given back to the budget.
9. The **Purchase orders** list can be filtered (drafts, in progress, late deliveries) and exported to CSV:
   orders, lines or invoices. The **FinOps** tab of the GLPI budget and the **Purchase orders** tab of the
   supplier show the same orders.

For a cloud purchase whose costs FinOps already imports, turn on **Already in the imported costs** on the
order: it is followed, but not counted a second time. A FinOps budget exceeded by the sum of the spent and
committed amounts triggers the **Budget exceeded by the purchase orders** alert (Setup > Notifications).
